<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuDefinition;

interface MenuStorageInterface
{
    public function find(string $code, ?string $locale = null): ?MenuDefinition;

    /**
     * @return list<MenuDefinition>
     */
    public function findAll(?string $locale = null): array;

    public function save(MenuDefinition $menu): void;

    public function delete(string $code, ?string $locale = null): void;
}
