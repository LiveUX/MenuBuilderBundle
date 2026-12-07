<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Event;

use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use Symfony\Contracts\EventDispatcher\Event;

final class MenuBeforeSaveEvent extends Event
{
    public function __construct(
        private MenuDefinition $menu,
    ) {
    }

    public function getMenu(): MenuDefinition
    {
        return $this->menu;
    }

    public function setMenu(MenuDefinition $menu): void
    {
        $this->menu = $menu;
    }
}
