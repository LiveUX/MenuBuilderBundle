<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;

interface MenuSourceInterface
{
    public function getKey(): string;

    public function getLabel(): string;

    public function getBadgeColor(): string;

    public function isSearchable(): bool;

    public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult;

    public function resolveItem(string $entityId): ?MenuSourceItem;
}
