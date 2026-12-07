<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

/**
 * Optional contract for menu sources capable of auto-populating live children at render time
 * whenever a menu node is marked as dynamic (e.g. "All Active Categories").
 */
interface DynamicMenuSourceInterface extends MenuSourceInterface
{
    /**
     * Returns dynamically resolved children for an optional parent entity ID (null = root level).
     *
     * @return list<MenuItemNode>
     */
    public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array;
}
