<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\UxIcons;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use Symfony\UX\Icons\IconFinderInterface;

/**
 * Integrates persisted MenuBuilder icons with `bin/console ux:icons:lock` and `ux:icons:warm-cache`
 * so database-driven menu icons are automatically locked and warmed for zero-latency production rendering.
 */
final readonly class MenuIconFinder implements IconFinderInterface
{
    private const string PREFIXED_ICON_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}(?::[a-z0-9][a-z0-9_-]{0,79})+\z/i';
    private const string LOCKABLE_ICON_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}:[a-z0-9][a-z0-9-]{0,79}\z/i';
    private const string LOCAL_ICON_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,79}\z/i';
    private const int MAX_RAW_DEPTH = 12;

    public function __construct(
        private MenuStorageInterface $storage,
        private ?string $iconDir = null,
    ) {
    }

    /**
     * @return iterable<string>
     */
    public function icons(): iterable
    {
        try {
            $menus = ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage)
                ? $this->storage->findAllForInspection(true)
                : $this->storage->findAll();
        } catch (\Throwable) {
            return [];
        }

        $resolvedBase = $this->resolveRealIconDir();
        $found = [];
        foreach ($menus as $menu) {
            $this->collectFromNodes($menu->items, $found, $resolvedBase);

            $draft = $menu->metadata['draft'] ?? null;
            if (is_array($draft) && isset($draft['items']) && is_array($draft['items'])) {
                $this->collectFromRaw($draft['items'], $found, 1, $resolvedBase);
            }
        }

        return array_values($found);
    }

    /**
     * @param list<MenuItemNode>                        $nodes
     * @param array<int|string, string>                 $found
     * @param array{dir: string, realBase: string}|null $resolvedBase
     */
    private function collectFromNodes(array $nodes, array &$found, ?array $resolvedBase): void
    {
        foreach ($nodes as $node) {
            $this->registerIfValid($node->icon, $found, $resolvedBase);
            if ($node->children !== []) {
                $this->collectFromNodes($node->children, $found, $resolvedBase);
            }
        }
    }

    /**
     * @param array<mixed, mixed>                       $rawItems
     * @param array<int|string, string>                 $found
     * @param array{dir: string, realBase: string}|null $resolvedBase
     */
    private function collectFromRaw(array $rawItems, array &$found, int $depth, ?array $resolvedBase, int &$scanned = 0): void
    {
        if ($depth > self::MAX_RAW_DEPTH || $scanned >= 2000) {
            return;
        }

        foreach ($rawItems as $raw) {
            if ($scanned >= 2000) {
                return;
            }
            if (!is_array($raw)) {
                continue;
            }
            ++$scanned;
            if (isset($raw['icon']) && is_string($raw['icon'])) {
                $this->registerIfValid($raw['icon'], $found, $resolvedBase);
            }
            if (isset($raw['children']) && is_array($raw['children'])) {
                $this->collectFromRaw($raw['children'], $found, $depth + 1, $resolvedBase, $scanned);
            }
        }
    }

    /**
     * @param array<int|string, string>                 $found
     * @param array{dir: string, realBase: string}|null $resolvedBase
     */
    private function registerIfValid(?string $icon, array &$found, ?array $resolvedBase): void
    {
        if ($icon === null) {
            return;
        }

        $trimmed = trim($icon);
        if ($trimmed === '' || str_contains($trimmed, '::')) {
            return;
        }

        if (str_contains($trimmed, ':')) {
            if (preg_match(self::PREFIXED_ICON_PATTERN, $trimmed) === 1) {
                foreach (explode(':', $trimmed) as $seg) {
                    if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $seg) === 1) {
                        return;
                    }
                }
                $canonical = $trimmed;
                $lower = strtolower($trimmed);
                if (
                    $lower !== $trimmed
                    && preg_match(self::LOCKABLE_ICON_PATTERN, $trimmed) === 1
                    && !$this->hasExactLocalSvgFile($trimmed, $resolvedBase)
                ) {
                    // Normalize mixed-case remote Iconify names (e.g. Lucide:Home -> lucide:home)
                    // so `bin/console ux:icons:lock` & `ux:icons:warm-cache` match Iconify sets.
                    $canonical = $lower;
                }
                $found[$canonical] = $canonical;
            }

            return;
        }

        // Skip single-token CSS icon classes (fa-home, bi-house, ri-*, ti-*, icon-*).
        if (preg_match('/^(?:fa|bi|ri|ti|icon)-/i', $trimmed) === 1) {
            return;
        }

        if (
            preg_match(self::LOCAL_ICON_PATTERN, $trimmed) === 1
            && preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $trimmed) !== 1
        ) {
            $found[$trimmed] = $trimmed;
        }
    }

    /**
     * @return array{dir: string, realBase: string}|null
     */
    private function resolveRealIconDir(): ?array
    {
        if ($this->iconDir === null || trim($this->iconDir) === '') {
            return null;
        }

        $normalizedIconDir = rtrim($this->iconDir, '/\\');
        $normalizedIconDir = $normalizedIconDir !== '' ? $normalizedIconDir : $this->iconDir;
        if (self::hasSymlinkInPathHierarchy($normalizedIconDir) || !is_dir($normalizedIconDir)) {
            return null;
        }

        $realBase = realpath($normalizedIconDir);
        if ($realBase === false) {
            return null;
        }

        return [
            'dir' => $normalizedIconDir,
            'realBase' => rtrim(str_replace('\\', '/', $realBase), '/'),
        ];
    }

    private static function hasSymlinkInPathHierarchy(string $path): bool
    {
        $cursor = rtrim($path, '/\\');
        $hops = 0;
        while ($cursor !== '' && $cursor !== '.' && $hops < 64) {
            ++$hops;
            $parent = \dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            if (!($hops > 1 && in_array($cursor, ['/var', '/tmp', '/etc', '/private'], true))) {
                clearstatcache(true, $cursor);
                if (is_link($cursor)) {
                    return true;
                }
            }
            $cursor = rtrim($parent, '/\\');
        }

        return false;
    }

    /**
     * @param array{dir: string, realBase: string}|null $resolvedBase
     */
    private function hasExactLocalSvgFile(string $prefixedIcon, ?array $resolvedBase): bool
    {
        if ($resolvedBase === null) {
            return false;
        }

        $segments = explode(':', $prefixedIcon);
        $cursor = $resolvedBase['dir'];
        $lastIndex = \count($segments) - 1;
        foreach ($segments as $index => $segment) {
            $cursor .= '/' . ($index === $lastIndex ? $segment . '.svg' : $segment);
            if (is_link($cursor)) {
                return false;
            }
        }

        if (!is_file($cursor)) {
            return false;
        }

        $realFile = realpath($cursor);
        if ($realFile === false) {
            return false;
        }

        $normalizedBase = $resolvedBase['realBase'];
        $normalizedFile = str_replace('\\', '/', $realFile);
        $expectedRelative = implode('/', $segments) . '.svg';

        return str_starts_with($normalizedFile, $normalizedBase . '/')
            && substr($normalizedFile, \strlen($normalizedBase) + 1) === $expectedRelative;
    }
}
