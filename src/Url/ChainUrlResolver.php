<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Url;

use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Source\RouteMenuSource;
use Symfony\Contracts\Service\ResetInterface;

final class ChainUrlResolver
{
    /** @var list<UrlResolverInterface> */
    private array $resolvers = [];

    /**
     * @param iterable<UrlResolverInterface> $resolvers
     */
    public function __construct(iterable $resolvers = [])
    {
        foreach ($resolvers as $resolver) {
            $this->resolvers[] = $resolver;
        }
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    public function warmUpForTree(array $nodes): void
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof SourceEntityUrlResolver) {
                $resolver->warmUpForTree($nodes);
            }
        }
    }

    public function reset(): void
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof ResetInterface && !$resolver instanceof RouteUrlResolver) {
                $resolver->reset();
            }
        }
    }

    /**
     * @return array{key: string, cacheable: bool}
     */
    public function getCacheContextState(): array
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof RouteUrlResolver) {
                return $resolver->getCacheContextState();
            }
        }

        return ['key' => '', 'cacheable' => true];
    }

    public function resolve(MenuItemNode $node): string
    {
        foreach ($this->resolvers as $resolver) {
            if (!$resolver->supports($node)) {
                continue;
            }

            $resolved = $resolver->resolve($node);
            if ($resolved !== null && $resolved !== '') {
                return $resolved;
            }
        }

        if (
            $node->type === RouteMenuSource::KEY
            && $node->routeParams !== []
            && $node->route === $node->entityId
            && $this->isEntityBacked($node)
        ) {
            return SourceEntityUrlResolver::UNRESOLVED_SENTINEL;
        }

        return $node->url !== '' ? $node->url : '#';
    }

    public function resolveFreshLabel(MenuItemNode $node): ?string
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof SourceEntityUrlResolver && $resolver->supports($node)) {
                return $resolver->resolveFreshLabel($node);
            }
        }

        return null;
    }

    public function isEntityBacked(MenuItemNode $node): bool
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof SourceEntityUrlResolver && $resolver->supports($node)) {
                return true;
            }
        }

        return false;
    }

    public function resolveFreshBadge(MenuItemNode $node): ?string
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof SourceEntityUrlResolver && $resolver->supports($node)) {
                return $resolver->resolveFreshBadge($node);
            }
        }

        return null;
    }
}
