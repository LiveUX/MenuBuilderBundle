<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\UxIcons;

use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

/**
 * Shared internal helper for CSS-class icon detection and bounded UX Icon tree bootstrapping/warming.
 */
final class IconNameHelper
{
    public const int MAX_SYNC_ICON_WARMS = 30;

    public static function isCssClassIcon(string $icon): bool
    {
        $trimmed = trim($icon);

        return !str_contains($trimmed, ':')
            && (str_contains($trimmed, ' ') || preg_match('/^(?:fa|bi|ri|ti|icon)-/i', $trimmed) === 1);
    }

    /**
     * Collects bounded pre-rendered SVGs and locked-icon names for editor bootstrapping in a single pass.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return array{svgs: array<string, string>, locked: list<string>}
     */
    public static function collectBootstrapIcons(array $nodes, IconProviderInterface $iconProvider, int $size = 15): array
    {
        if (!$iconProvider->isAvailable()) {
            return ['svgs' => [], 'locked' => []];
        }

        $svgs = [];
        $locked = [];
        $seen = [];
        $warmedCount = 0;

        self::walkBootstrap($nodes, $iconProvider, $size, $svgs, $locked, $seen, $warmedCount);

        return [
            'svgs' => $svgs,
            'locked' => array_keys($locked),
        ];
    }

    /**
     * Pre-warms (bounded) UX Icon names referenced in a saved menu tree.
     *
     * @param list<MenuItemNode> $nodes
     */
    public static function warmTreeIcons(array $nodes, IconProviderInterface $iconProvider, int $size = 16): void
    {
        if (!$iconProvider->isAvailable()) {
            return;
        }

        $seen = [];
        $warmedCount = 0;
        self::walkWarm($nodes, $iconProvider, $size, $seen, $warmedCount);
    }

    /**
     * @param list<MenuItemNode>    $nodes
     * @param array<string, string> $svgs
     * @param array<string, bool>   $locked
     * @param array<string, bool>   $seen
     */
    private static function walkBootstrap(
        array $nodes,
        IconProviderInterface $iconProvider,
        int $size,
        array &$svgs,
        array &$locked,
        array &$seen,
        int &$warmedCount,
    ): void {
        foreach ($nodes as $node) {
            if ($node->icon !== null && $node->icon !== '' && !isset($seen[$node->icon])) {
                $seen[$node->icon] = true;
                if (!self::isCssClassIcon($node->icon)) {
                    $isLocked = $iconProvider->isIconLocked($node->icon);
                    if ($isLocked) {
                        $locked[$node->icon] = true;
                    }
                    if ($isLocked || $warmedCount < self::MAX_SYNC_ICON_WARMS) {
                        if (!$isLocked) {
                            ++$warmedCount;
                        }
                        $rendered = $iconProvider->warmAndRender($node->icon, $size);
                        if ($rendered !== '') {
                            $svgs[$node->icon] = $rendered;
                        }
                    }
                }
            }
            if ($node->children !== []) {
                self::walkBootstrap($node->children, $iconProvider, $size, $svgs, $locked, $seen, $warmedCount);
            }
        }
    }

    /**
     * @param list<MenuItemNode>  $nodes
     * @param array<string, bool> $seen
     */
    private static function walkWarm(
        array $nodes,
        IconProviderInterface $iconProvider,
        int $size,
        array &$seen,
        int &$warmedCount,
    ): void {
        if ($warmedCount >= self::MAX_SYNC_ICON_WARMS) {
            return;
        }

        foreach ($nodes as $node) {
            if ($warmedCount >= self::MAX_SYNC_ICON_WARMS) {
                return;
            }
            if ($node->icon !== null && $node->icon !== '' && !isset($seen[$node->icon])) {
                $seen[$node->icon] = true;
                if (!self::isCssClassIcon($node->icon)) {
                    if (!$iconProvider->isIconLocked($node->icon)) {
                        ++$warmedCount;
                    }
                    $iconProvider->warmAndRender($node->icon, $size);
                }
            }
            if ($node->children !== []) {
                self::walkWarm($node->children, $iconProvider, $size, $seen, $warmedCount);
            }
        }
    }
}
