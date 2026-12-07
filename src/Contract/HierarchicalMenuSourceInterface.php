<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

/**
 * Optional contract for tree-structured sources (e.g. product categories)
 * enabling one-click "Add with Sub-items" in the menu builder UI.
 */
interface HierarchicalMenuSourceInterface extends MenuSourceInterface
{
    /**
     * Resolves the requested entity and its active descendant subtree up to $maxDepth levels.
     *
     * @return list<MenuItemNode>
     */
    public function resolveSubtree(string $entityId, int $maxDepth = 3): array;
}
