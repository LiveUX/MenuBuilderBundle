<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Url;

use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class RouteUrlResolver implements UrlResolverInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function supports(MenuItemNode $node): bool
    {
        return $node->route !== null && $node->route !== '';
    }

    public function resolve(MenuItemNode $node): ?string
    {
        if ($node->route === null || $node->route === '') {
            return null;
        }

        try {
            return $this->urlGenerator->generate($node->route, $node->routeParams);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
