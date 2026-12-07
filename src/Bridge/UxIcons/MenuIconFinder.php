<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\UxIcons;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use Symfony\UX\Icons\IconFinderInterface;

/**
 * Integrates persisted MenuBuilder icons with `bin/console ux:icons:lock` and `ux:icons:warm-cache`
 * so database-driven menu icons are automatically locked and warmed for zero-latency production rendering.
 */
final readonly class MenuIconFinder implements IconFinderInterface
{
    private const string PREFIXED_ICON_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}(?::[a-z0-9][a-z0-9_-]{0,79})+\z/';
    private const string LOCAL_ICON_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,79}\z/i';
    private const int MAX_RAW_DEPTH = 12;

    public function __construct(
        private MenuStorageInterface $storage,
    ) {
    }

    /**
     * @return iterable<string>
     */
    public function icons(): iterable
    {
        try {
            $menus = $this->storage->findAll();
        } catch (\Throwable) {
            return [];
        }

        $found = [];
        foreach ($menus as $menu) {
            $this->collectFromNodes($menu->items, $found);

            $draft = $menu->metadata['draft'] ?? null;
            if (is_array($draft) && isset($draft['items']) && is_array($draft['items'])) {
                $this->collectFromRaw($draft['items'], $found, 1);
            }
        }

        return array_keys($found);
    }

    /**
     * @param list<MenuItemNode>  $nodes
     * @param array<string, bool> $found
     */
    private function collectFromNodes(array $nodes, array &$found): void
    {
        foreach ($nodes as $node) {
            $this->registerIfValid($node->icon, $found);
            if ($node->children !== []) {
                $this->collectFromNodes($node->children, $found);
            }
        }
    }

    /**
     * @param array<mixed, mixed> $rawItems
     * @param array<string, bool> $found
     */
    private function collectFromRaw(array $rawItems, array &$found, int $depth): void
    {
        if ($depth > self::MAX_RAW_DEPTH) {
            return;
        }

        foreach ($rawItems as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            if (isset($raw['icon']) && is_string($raw['icon'])) {
                $this->registerIfValid($raw['icon'], $found);
            }
            if (isset($raw['children']) && is_array($raw['children'])) {
                $this->collectFromRaw($raw['children'], $found, $depth + 1);
            }
        }
    }

    /**
     * @param array<string, bool> $found
     */
    private function registerIfValid(?string $icon, array &$found): void
    {
        if ($icon === null) {
            return;
        }

        $trimmed = trim($icon);
        if ($trimmed === '' || str_contains($trimmed, '::')) {
            return;
        }

        if (str_contains($trimmed, ':')) {
            $normalized = strtolower($trimmed);
            if (preg_match(self::PREFIXED_ICON_PATTERN, $normalized) === 1) {
                $found[$normalized] = true;
            }

            return;
        }

        // Skip single-token CSS icon classes (fa-home, bi-house, ri-*, ti-*, icon-*).
        if (preg_match('/^(?:fa|bi|ri|ti|icon)-/i', $trimmed) === 1) {
            return;
        }

        if (preg_match(self::LOCAL_ICON_PATTERN, $trimmed) === 1) {
            $found[$trimmed] = true;
        }
    }
}
