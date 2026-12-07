<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

interface UrlResolverInterface
{
    public function supports(MenuItemNode $node): bool;

    public function resolve(MenuItemNode $node): ?string;
}
