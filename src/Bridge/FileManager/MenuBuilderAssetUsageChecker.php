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
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Auto-registered when liveux/file-manager-bundle is installed.
 * Warns administrators before deleting an image or folder referenced inside MenuBuilder menus.
 */
final class MenuBuilderAssetUsageChecker implements AssetUsageCheckerInterface, ResetInterface
{
    private const int MAX_DRAFT_DEPTH = 12;
    private const int MAX_SCANNED_DRAFT_NODES = 2000;

    /** @var array<int|string, bool> */
    private readonly array $mediaKeys;

    /**
     * @var array{
     *     version: int,
     *     entries: list<array{
     *         dedupeKey: string,
     *         label: string,
     *         entityId: string,
     *         values: list<array{file: list<string>, folder: list<string>}>,
     *     }>,
     * }|null
     */
    private ?array $indexedSnapshot = null;

    /**
     * @param array<int|string, array<string, mixed>> $extraFields
     */
    public function __construct(
        private readonly MenuStorageInterface $storage,
        array $extraFields = [],
        private readonly ?MenuManager $menuManager = null,
    ) {
        $keys = ['bannerImage' => true];
        foreach ($extraFields as $fieldName => $cfg) {
            if ($fieldName === '') {
                continue;
            }
            $type = is_string($cfg['type'] ?? null) ? $cfg['type'] : '';
            if ($type === 'image' || $type === 'url') {
                $keys[$fieldName] = true;
            }
        }
        $this->mediaKeys = $keys;
    }

    public function reset(): void
    {
        $this->indexedSnapshot = null;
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
        $candidateLookup = array_fill_keys($candidates, true);

        $entries = $this->getIndexedMediaEntries();
        $refs = [];
        $seen = [];

        foreach ($entries as $entry) {
            if (isset($seen[$entry['dedupeKey']])) {
                continue;
            }
            if ($this->entryMatchesCandidates($entry['values'], $candidates, $candidateLookup, $isFolder)) {
                $seen[$entry['dedupeKey']] = true;
                $refs[] = new AssetUsageReference(
                    label: $entry['label'],
                    type: 'MenuBuilder',
                    entityId: $entry['entityId'],
                );
            }
        }

        return $refs;
    }

    /**
     * @return list<array{
     *     dedupeKey: string,
     *     label: string,
     *     entityId: string,
     *     values: list<array{file: list<string>, folder: list<string>}>,
     * }>
     */
    private function getIndexedMediaEntries(): array
    {
        if ($this->menuManager !== null) {
            $currentVersion = $this->menuManager->getRuntimeVersion();
            if ($this->indexedSnapshot !== null && $this->indexedSnapshot['version'] === $currentVersion) {
                return $this->indexedSnapshot['entries'];
            }
            $entries = $this->buildMediaEntries();
            $this->indexedSnapshot = [
                'version' => $currentVersion,
                'entries' => $entries,
            ];

            return $entries;
        }

        return $this->buildMediaEntries();
    }

    /**
     * @return list<array{
     *     dedupeKey: string,
     *     label: string,
     *     entityId: string,
     *     values: list<array{file: list<string>, folder: list<string>}>,
     * }>
     */
    private function buildMediaEntries(): array
    {
        $entries = [];
        $menus = ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage)
            ? $this->storage->findAllForInspection(true)
            : $this->storage->findAll();
        foreach ($menus as $menu) {
            $this->collectFromMenuNodes($menu->items, $menu, 'published', $entries);

            $draft = $menu->metadata['draft'] ?? null;
            if (is_array($draft) && isset($draft['items']) && is_array($draft['items'])) {
                $scannedCount = 0;
                $this->collectFromRawItems($draft['items'], $menu, $entries, 1, $scannedCount);
            }
        }

        return $entries;
    }

    /**
     * @param list<MenuItemNode> $nodes
     * @param list<array{
     *     dedupeKey: string,
     *     label: string,
     *     entityId: string,
     *     values: list<array{file: list<string>, folder: list<string>}>,
     * }> $entries
     */
    private function collectFromMenuNodes(
        array $nodes,
        MenuDefinition $menu,
        string $status,
        array &$entries,
    ): void {
        foreach ($nodes as $node) {
            if ($node->extra !== []) {
                $values = $this->extractMediaValues($node->extra);
                if ($values !== []) {
                    $entries[] = $this->createMediaEntry($menu, $status, $node->id, $node->label, $values);
                }
            }
            if ($node->children !== []) {
                $this->collectFromMenuNodes($node->children, $menu, $status, $entries);
            }
        }
    }

    /**
     * @param array<mixed, mixed> $rawItems
     * @param list<array{
     *     dedupeKey: string,
     *     label: string,
     *     entityId: string,
     *     values: list<array{file: list<string>, folder: list<string>}>,
     * }> $entries
     */
    private function collectFromRawItems(
        array $rawItems,
        MenuDefinition $menu,
        array &$entries,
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
            if (isset($raw['extra']) && is_array($raw['extra']) && $raw['extra'] !== []) {
                $values = $this->extractMediaValues($raw['extra']);
                if ($values !== []) {
                    $itemId = is_string($raw['id'] ?? null) ? $raw['id'] : 'draft';
                    $itemLabel = is_string($raw['label'] ?? null) ? $raw['label'] : $itemId;
                    $entries[] = $this->createMediaEntry($menu, 'draft', $itemId, $itemLabel, $values);
                }
            }
            if (isset($raw['children']) && is_array($raw['children'])) {
                $this->collectFromRawItems($raw['children'], $menu, $entries, $depth + 1, $scannedCount);
            }
        }
    }

    /**
     * @param list<array{file: list<string>, folder: list<string>}> $values
     *
     * @return array{
     *     dedupeKey: string,
     *     label: string,
     *     entityId: string,
     *     values: list<array{file: list<string>, folder: list<string>}>,
     * }
     */
    private function createMediaEntry(
        MenuDefinition $menu,
        string $status,
        string $itemId,
        string $itemLabel,
        array $values,
    ): array {
        $locSuffix = $menu->locale !== null ? '/' . $menu->locale : '';
        $safeId = self::sanitizeDisplayToken($itemId, 'draft', 128);
        $safeLabel = self::sanitizeDisplayToken($itemLabel, $safeId, 255);

        return [
            'dedupeKey' => $menu->code . '|' . ($menu->locale ?? '') . '|' . $status . '|' . $safeId,
            'label' => sprintf('%s%s (%s) > %s', $menu->code, $locSuffix, $status, $safeLabel),
            'entityId' => $menu->code . '#' . $safeId,
            'values' => $values,
        ];
    }

    private static function sanitizeDisplayToken(string $raw, string $fallback, int $maxChars): string
    {
        $utf8 = preg_match('//u', $raw) === 1 ? $raw : mb_scrub($raw, 'UTF-8');
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, $maxChars, 'UTF-8') : $fallback;
    }

    private static function isCleanUtf8Path(string $value, int $maxBytes = 4096): bool
    {
        return $value !== ''
            && \strlen($value) <= $maxBytes
            && !str_contains($value, '%00')
            && preg_match('//u', $value) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    /**
     * @param array<mixed, mixed> $extra
     *
     * @return list<array{file: list<string>, folder: list<string>}>
     */
    private function extractMediaValues(array $extra): array
    {
        $values = [];
        foreach ($extra as $key => $val) {
            if (!is_string($val) || (string) $key === 'bannerUrl' || !isset($this->mediaKeys[$key])) {
                continue;
            }
            $variants = $this->normalizeValueVariants($val);
            if ($variants !== null) {
                $values[] = $variants;
            }
        }

        return $values;
    }

    /**
     * @return array{file: list<string>, folder: list<string>}|null
     */
    private function normalizeValueVariants(string $rawValue): ?array
    {
        if (!self::isCleanUtf8Path($rawValue)) {
            return null;
        }
        $clean = trim(str_replace('\\', '/', $rawValue));
        if ($clean === '') {
            return null;
        }

        $qPos = strpos($clean, '?');
        if ($qPos !== false) {
            $clean = substr($clean, 0, $qPos);
        }
        $hPos = strpos($clean, '#');
        if ($hPos !== false) {
            $clean = substr($clean, 0, $hPos);
        }
        if ($clean === '') {
            return null;
        }

        $fileVariants = $this->computeVariants($clean, false);
        $folderVariants = $this->computeVariants($clean, true);
        if ($fileVariants === [] && $folderVariants === []) {
            return null;
        }

        return [
            'file' => $fileVariants,
            'folder' => $folderVariants,
        ];
    }

    /**
     * @return list<string>
     */
    private function computeVariants(string $clean, bool $isFolder): array
    {
        $variantsMap = [];
        $addVariant = static function (string $value) use (&$variantsMap, $isFolder): void {
            if (!self::isCleanUtf8Path($value)) {
                return;
            }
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

        return array_values($variantsMap);
    }

    /**
     * @param list<array{file: list<string>, folder: list<string>}> $values
     * @param list<string>                                          $candidates
     * @param array<string, true>                                   $candidateLookup
     */
    private function entryMatchesCandidates(array $values, array $candidates, array $candidateLookup, bool $isFolder): bool
    {
        $slot = $isFolder ? 'folder' : 'file';
        foreach ($values as $variantPair) {
            foreach ($variantPair[$slot] as $variant) {
                if (isset($candidateLookup[$variant])) {
                    return true;
                }
                if ($isFolder) {
                    foreach ($candidates as $candidate) {
                        if (str_starts_with($variant, $candidate . '/')) {
                            return true;
                        }
                    }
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
        if (!self::isCleanUtf8Path($path)) {
            return [];
        }
        $normalized = preg_replace('#/+#', '/', str_replace('\\', '/', trim($path))) ?? trim($path);
        $rel = mb_strtolower(trim($normalized, '/'), 'UTF-8');
        if ($rel === '') {
            return [];
        }

        $relVariants = [$rel];
        $rawDecodedRel = rawurldecode($normalized);
        if (self::isCleanUtf8Path($rawDecodedRel)) {
            $decodedRel = mb_strtolower(trim($rawDecodedRel, '/'), 'UTF-8');
            if ($decodedRel !== '' && $decodedRel !== $rel) {
                $relVariants[] = $decodedRel;
            }
        }

        $rawUrlPrefix = $volume->urlPrefix ?? '';
        if ($rawUrlPrefix !== '' && !self::isCleanUtf8Path($rawUrlPrefix)) {
            return [];
        }
        $prefixRaw = str_replace('\\', '/', trim($rawUrlPrefix));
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
        $rawDecodedPrefix = rawurldecode($prefixRaw);
        if (self::isCleanUtf8Path($rawDecodedPrefix)) {
            $decodedPrefix = mb_strtolower(rtrim($rawDecodedPrefix, '/'), 'UTF-8');
            if ($decodedPrefix !== '' && $decodedPrefix !== $prefixVariants[0]) {
                $prefixVariants[] = $decodedPrefix;
            }
        }

        $prefixPath = parse_url($prefixRaw, \PHP_URL_PATH);
        if (is_string($prefixPath) && self::isCleanUtf8Path($prefixPath)) {
            $normPath = mb_strtolower(rtrim($prefixPath, '/'), 'UTF-8');
            if ($normPath !== '' && !in_array($normPath, $prefixVariants, true)) {
                $prefixVariants[] = $normPath;
            }
            $rawDecodedPrefixPath = rawurldecode($prefixPath);
            if (self::isCleanUtf8Path($rawDecodedPrefixPath)) {
                $decodedPrefixPath = mb_strtolower(rtrim($rawDecodedPrefixPath, '/'), 'UTF-8');
                if ($decodedPrefixPath !== '' && !in_array($decodedPrefixPath, $prefixVariants, true)) {
                    $prefixVariants[] = $decodedPrefixPath;
                }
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
