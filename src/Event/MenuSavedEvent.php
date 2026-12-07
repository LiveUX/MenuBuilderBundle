<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Event;

use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use Symfony\Contracts\EventDispatcher\Event;

final class MenuSavedEvent extends Event
{
    public function __construct(
        private readonly MenuDefinition $menu,
    ) {
    }

    public function getMenu(): MenuDefinition
    {
        return $this->menu;
    }
}
