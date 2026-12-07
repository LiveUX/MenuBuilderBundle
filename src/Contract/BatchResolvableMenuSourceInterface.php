<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;

/**
 * Optional capability for MenuSourceInterface implementations to resolve
 * multiple entity IDs in a single query (eliminates N+1 on menu render).
 */
interface BatchResolvableMenuSourceInterface extends MenuSourceInterface
{
    /**
     * @param list<string> $entityIds
     *
     * @return array<int|string, MenuSourceItem> Map of entityId => MenuSourceItem
     */
    public function resolveItems(array $entityIds): array;
}
