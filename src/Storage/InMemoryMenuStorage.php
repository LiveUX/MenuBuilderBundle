<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Storage;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;

final class InMemoryMenuStorage implements MenuStorageInterface
{
    /** @var array<string, MenuDefinition> */
    private array $menus = [];

    public function find(string $code, ?string $locale = null): ?MenuDefinition
    {
        return $this->menus[$this->buildKey($code, $locale)] ?? null;
    }

    public function findAll(?string $locale = null): array
    {
        if ($locale === null) {
            return array_values($this->menus);
        }

        $expectedLocale = $locale === '' ? null : $locale;

        return array_values(array_filter(
            $this->menus,
            static fn (MenuDefinition $menu): bool => ($menu->locale !== null && $menu->locale !== '' ? $menu->locale : null) === $expectedLocale,
        ));
    }

    public function save(MenuDefinition $menu): void
    {
        $this->menus[$this->buildKey($menu->code, $menu->locale)] = $menu;
    }

    public function delete(string $code, ?string $locale = null): void
    {
        unset($this->menus[$this->buildKey($code, $locale)]);
    }

    public function hasCode(string $code): bool
    {
        foreach ($this->menus as $menu) {
            if ($menu->code === $code) {
                return true;
            }
        }

        return false;
    }

    public function deleteByCode(string $code): int
    {
        $deleted = 0;
        foreach ($this->menus as $key => $menu) {
            if ($menu->code === $code) {
                unset($this->menus[$key]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    private function buildKey(string $code, ?string $locale): string
    {
        return $code . "\0" . ($locale !== null && $locale !== '' ? $locale : '*');
    }
}
