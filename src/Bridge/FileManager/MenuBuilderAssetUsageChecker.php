<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\FileManager;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\FileManagerBundle\Usage\AssetUsageReference;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

/**
 * Auto-registered when liveux/file-manager-bundle is installed.
 * Warns administrators before deleting an image or folder referenced inside MenuBuilder menus.
 */
final readonly class MenuBuilderAssetUsageChecker implements AssetUsageCheckerInterface
{
    private const int MAX_DRAFT_DEPTH = 12;
    private const int MAX_SCANNED_DRAFT_NODES = 2000;

    /**
     * @param array<string, array<string, mixed>> $extraFields
     */
    public function __construct(
        private MenuStorageInterface $storage,
        private array $extraFields = [],
    ) {
    }

    public function findUsages(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $path,
        bool $isFolder = false,
    ): array {
        $candidates = $this->buildCandidates($volume, $path);
        if ($candidates === []) {
            return [];
        }

        $mediaKeys = $this->resolveCandidateExtraKeys();
        $refs = [];
        $seen = [];

        foreach ($this->storage->findAll() as $menu) {
            $this->scanMenuNodes($menu->items, $menu, 'published', $candidates, $isFolder, $mediaKeys, $seen, $refs);

            $draft = $menu->metadata['draft'] ?? null;
            if (is_array($draft) && isset($draft['items']) && is_array($draft['items'])) {
                $scannedCount = 0;
                $this->scanRawItems($draft['items'], $menu, $candidates, $isFolder, $mediaKeys, $seen, $refs, 1, $scannedCount);
            }
        }

        return $refs;
    }

    /**
     * @param list<MenuItemNode>        $nodes
     * @param list<string>              $candidates
     * @param array<string, bool>       $mediaKeys
     * @param array<string, bool>       $seen
     * @param list<AssetUsageReference> $refs
     */
    private function scanMenuNodes(
        array $nodes,
        MenuDefinition $menu,
        string $status,
        array $candidates,
        bool $isFolder,
        array $mediaKeys,
        array &$seen,
        array &$refs,
    ): void {
        foreach ($nodes as $node) {
            if ($this->extraMatchesCandidates($node->extra, $candidates, $isFolder, $mediaKeys)) {
                $this->appendReference($menu, $status, $node->id, $node->label, $seen, $refs);
            }
            if ($node->children !== []) {
                $this->scanMenuNodes($node->children, $menu, $status, $candidates, $isFolder, $mediaKeys, $seen, $refs);
            }
        }
    }

    /**
     * @param array<mixed, mixed>       $rawItems
     * @param list<string>              $candidates
     * @param array<string, bool>       $mediaKeys
     * @param array<string, bool>       $seen
     * @param list<AssetUsageReference> $refs
     */
    private function scanRawItems(
        array $rawItems,
        MenuDefinition $menu,
        array $candidates,
        bool $isFolder,
        array $mediaKeys,
        array &$seen,
        array &$refs,
        int $depth,
        int &$scannedCount,
    ): void {
        if ($depth > self::MAX_DRAFT_DEPTH || $scannedCount >= self::MAX_SCANNED_DRAFT_NODES) {
            return;
        }

        foreach ($rawItems as $raw) {
            if ($scannedCount >= self::MAX_SCANNED_DRAFT_NODES) {
                return;
            }
            if (!is_array($raw)) {
                continue;
            }
            ++$scannedCount;
            $itemId = is_string($raw['id'] ?? null) ? $raw['id'] : 'draft';
            $itemLabel = is_string($raw['label'] ?? null) ? $raw['label'] : $itemId;
            $rawExtra = isset($raw['extra']) && is_array($raw['extra']) ? $raw['extra'] : [];

            if ($this->extraMatchesCandidates($rawExtra, $candidates, $isFolder, $mediaKeys)) {
                $this->appendReference($menu, 'draft', $itemId, $itemLabel, $seen, $refs);
            }
            if (isset($raw['children']) && is_array($raw['children'])) {
                $this->scanRawItems($raw['children'], $menu, $candidates, $isFolder, $mediaKeys, $seen, $refs, $depth + 1, $scannedCount);
            }
        }
    }

    /**
     * @param array<string, bool>       $seen
     * @param list<AssetUsageReference> $refs
     */
    private function appendReference(
        MenuDefinition $menu,
        string $status,
        string $itemId,
        string $itemLabel,
        array &$seen,
        array &$refs,
    ): void {
        $dedupeKey = $menu->code . '|' . ($menu->locale ?? '') . '|' . $status . '|' . $itemId;
        if (isset($seen[$dedupeKey])) {
            return;
        }
        $seen[$dedupeKey] = true;

        $locSuffix = $menu->locale !== null ? '/' . $menu->locale : '';
        $displayLabel = trim($itemLabel) !== '' ? trim($itemLabel) : $itemId;
        $refs[] = new AssetUsageReference(
            label: sprintf('%s%s (%s) > %s', $menu->code, $locSuffix, $status, $displayLabel),
            type: 'MenuBuilder',
            entityId: $menu->code . '#' . $itemId,
        );
    }

    /**
     * @param array<mixed, mixed> $extra
     * @param list<string>        $candidates
     * @param array<string, bool> $mediaKeys
     */
    private function extraMatchesCandidates(array $extra, array $candidates, bool $isFolder, array $mediaKeys): bool
    {
        foreach ($extra as $key => $val) {
            if (!is_string($val)) {
                continue;
            }
            if ((string) $key === 'bannerUrl' || !isset($mediaKeys[$key])) {
                continue;
            }
            if ($this->valueMatchesCandidates($val, $candidates, $isFolder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, bool>
     */
    private function resolveCandidateExtraKeys(): array
    {
        $keys = ['bannerImage' => true];
        foreach ($this->extraFields as $fieldName => $cfg) {
            if ($fieldName === '') {
                continue;
            }
            $type = is_string($cfg['type'] ?? null) ? $cfg['type'] : '';
            if ($type === 'image' || $type === 'url') {
                $keys[$fieldName] = true;
            }
        }

        return $keys;
    }

    /**
     * @param list<string> $candidates
     */
    private function valueMatchesCandidates(string $rawValue, array $candidates, bool $isFolder): bool
    {
        $clean = trim(str_replace('\\', '/', $rawValue));
        if ($clean === '') {
            return false;
        }

        $qPos = strpos($clean, '?');
        if ($qPos !== false) {
            $clean = substr($clean, 0, $qPos);
        }
        $hPos = strpos($clean, '#');
        if ($hPos !== false) {
            $clean = substr($clean, 0, $hPos);
        }

        $variantsMap = [];
        $addVariant = static function (string $value) use (&$variantsMap, $isFolder): void {
            $collapsed = preg_replace('#(?<!:)/+#', '/', $value) ?? $value;
            $lower = mb_strtolower($collapsed, 'UTF-8');
            if ($isFolder) {
                $lower = rtrim($lower, '/');
            }
            if ($lower === '') {
                return;
            }
            $variantsMap[$lower] = $lower;
            $trimmed = ltrim($lower, '/');
            if ($trimmed !== '') {
                $variantsMap[$trimmed] = $trimmed;
            }
        };

        $addVariant($clean);
        $decoded = rawurldecode($clean);
        if ($decoded !== $clean) {
            $addVariant($decoded);
        }

        $parsedPath = parse_url($clean, \PHP_URL_PATH);
        if (is_string($parsedPath) && $parsedPath !== '') {
            $addVariant($parsedPath);
            $decodedPath = rawurldecode($parsedPath);
            if ($decodedPath !== $parsedPath) {
                $addVariant($decodedPath);
            }
        }

        $normalizedVariants = array_values($variantsMap);
        foreach ($candidates as $candidate) {
            foreach ($normalizedVariants as $variant) {
                if (!$isFolder && $variant === $candidate) {
                    return true;
                }
                if ($isFolder && ($variant === $candidate || str_starts_with($variant, $candidate . '/'))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function buildCandidates(VolumeConfig $volume, string $path): array
    {
        $normalized = preg_replace('#/+#', '/', str_replace('\\', '/', trim($path))) ?? trim($path);
        $rel = mb_strtolower(trim($normalized, '/'), 'UTF-8');
        if ($rel === '') {
            return [];
        }

        $relVariants = [$rel];
        $decodedRel = mb_strtolower(trim(rawurldecode($normalized), '/'), 'UTF-8');
        if ($decodedRel !== '' && $decodedRel !== $rel) {
            $relVariants[] = $decodedRel;
        }

        $prefixRaw = str_replace('\\', '/', trim($volume->urlPrefix ?? ''));
        $prefixRaw = rtrim(preg_replace('#(?<!:)/+#', '/', $prefixRaw) ?? $prefixRaw, '/');
        $candidates = [];

        if ($prefixRaw === '') {
            foreach ($relVariants as $r) {
                $candidates[$r] = $r;
                $prefixed = '/' . $r;
                $candidates[$prefixed] = $prefixed;
            }

            return array_values($candidates);
        }

        $prefixVariants = [mb_strtolower($prefixRaw, 'UTF-8')];
        $decodedPrefix = mb_strtolower(rtrim(rawurldecode($prefixRaw), '/'), 'UTF-8');
        if ($decodedPrefix !== '' && $decodedPrefix !== $prefixVariants[0]) {
            $prefixVariants[] = $decodedPrefix;
        }

        $prefixPath = parse_url($prefixRaw, \PHP_URL_PATH);
        if (is_string($prefixPath) && $prefixPath !== '') {
            $normPath = mb_strtolower(rtrim($prefixPath, '/'), 'UTF-8');
            if ($normPath !== '' && !in_array($normPath, $prefixVariants, true)) {
                $prefixVariants[] = $normPath;
            }
            $decodedPrefixPath = mb_strtolower(rtrim(rawurldecode($prefixPath), '/'), 'UTF-8');
            if ($decodedPrefixPath !== '' && !in_array($decodedPrefixPath, $prefixVariants, true)) {
                $prefixVariants[] = $decodedPrefixPath;
            }
        }

        foreach ($prefixVariants as $prefix) {
            foreach ($relVariants as $r) {
                $full = $prefix . '/' . $r;
                $candidates[$full] = $full;
                $trimmedFull = ltrim($full, '/');
                if ($trimmedFull !== '') {
                    $candidates[$trimmedFull] = $trimmedFull;
                }
            }
        }

        return array_values($candidates);
    }
}
