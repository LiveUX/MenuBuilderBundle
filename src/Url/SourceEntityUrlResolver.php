<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Url;

use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Source\RouteMenuSource;
use Symfony\Contracts\Service\ResetInterface;

final class SourceEntityUrlResolver implements UrlResolverInterface, ResetInterface
{
    public const string UNRESOLVED_SENTINEL = '__liveux_unresolved__';

    /** @var array<string, array<int|string, MenuSourceItem|null>> sourceKey => [entityId => item|null] */
    private array $preloadedItems = [];

    public function __construct(
        private readonly MenuSourceRegistry $sourceRegistry,
    ) {
    }

    /**
     * Batch-preloads source items for all entity nodes in a tree (1 query per source type).
     * Missing/deleted/unpublished IDs are cached as null to prevent fallback N+1 queries.
     *
     * @param list<MenuItemNode> $nodes
     */
    public function warmUpForTree(array $nodes): void
    {
        $idsBySource = [];
        $this->collectEntityIds($nodes, $idsBySource);

        foreach ($idsBySource as $rawSourceKey => $ids) {
            $sourceKey = (string) $rawSourceKey;
            if (!$this->sourceRegistry->has($sourceKey)) {
                continue;
            }

            $source = $this->sourceRegistry->get($sourceKey);
            if (!$source instanceof BatchResolvableMenuSourceInterface) {
                continue;
            }

            $alreadyLoaded = $this->preloadedItems[$sourceKey] ?? [];
            $uniqueIds = array_values(array_filter(
                array_unique($ids),
                static fn (string $id): bool => !array_key_exists($id, $alreadyLoaded),
            ));
            if ($uniqueIds === []) {
                continue;
            }

            $resolvedItems = $source->resolveItems($uniqueIds);
            foreach ($uniqueIds as $id) {
                $this->preloadedItems[$sourceKey][$id] = null;
            }

            $isList = array_is_list($resolvedItems);
            $requestedLookup = array_fill_keys($uniqueIds, true);
            foreach ($resolvedItems as $resolvedKey => $item) {
                $keyStr = (string) $resolvedKey;
                $isStringAlias = is_string($resolvedKey) && isset($requestedLookup[$keyStr]) && $keyStr !== $item->entityId;
                $isRemappedIntAlias = is_int($resolvedKey)
                    && !$isList
                    && isset($requestedLookup[$keyStr])
                    && $keyStr !== $item->entityId
                    && (!isset($requestedLookup[$item->entityId]) || (($resolvedItems[$item->entityId] ?? null)?->entityId === $item->entityId));
                if ($isStringAlias || $isRemappedIntAlias) {
                    $this->preloadedItems[$sourceKey][$keyStr] = $item;
                }
                $this->preloadedItems[$sourceKey][$item->entityId] = $item;
            }
        }
    }

    public function reset(): void
    {
        $this->preloadedItems = [];
    }

    public function supports(MenuItemNode $node): bool
    {
        return $node->entityId !== null
            && $node->entityId !== ''
            && $this->sourceRegistry->has($node->type);
    }

    public function resolve(MenuItemNode $node): ?string
    {
        if ($node->entityId === null || $node->entityId === '' || !$this->sourceRegistry->has($node->type)) {
            return null;
        }

        // Delegate parameterized application routes directly to RouteUrlResolver before attempting parameterless generation.
        if ($this->isParameterizedAppRoute($node)) {
            return null;
        }

        $resolved = $this->resolveSourceItem($node);
        if ($resolved === null) {
            return self::UNRESOLVED_SENTINEL;
        }

        return $resolved->url;
    }

    public function resolveFreshLabel(MenuItemNode $node): ?string
    {
        return $this->resolveSourceItem($node)?->label;
    }

    public function resolveFreshBadge(MenuItemNode $node): ?string
    {
        return $this->resolveSourceItem($node)?->badge;
    }

    public function resolveSourceItem(MenuItemNode $node): ?MenuSourceItem
    {
        if (
            $node->entityId === null
            || $node->entityId === ''
            || $this->isParameterizedAppRoute($node)
            || !$this->sourceRegistry->has($node->type)
        ) {
            return null;
        }

        if (isset($this->preloadedItems[$node->type]) && array_key_exists($node->entityId, $this->preloadedItems[$node->type])) {
            return $this->preloadedItems[$node->type][$node->entityId];
        }

        $resolved = $this->sourceRegistry->get($node->type)->resolveItem($node->entityId);
        $this->preloadedItems[$node->type][$node->entityId] = $resolved;

        return $resolved;
    }

    private function isParameterizedAppRoute(MenuItemNode $node): bool
    {
        return $node->type === RouteMenuSource::KEY
            && $node->routeParams !== []
            && $node->route === $node->entityId;
    }

    /**
     * @param list<MenuItemNode>              $nodes
     * @param array<int|string, list<string>> $idsBySource
     */
    private function collectEntityIds(array $nodes, array &$idsBySource): void
    {
        foreach ($nodes as $node) {
            if (!$this->isParameterizedAppRoute($node) && $node->type !== 'divider' && $node->type !== 'heading' && $node->entityId !== null && $node->entityId !== '') {
                $idsBySource[$node->type][] = $node->entityId;
            }

            if ($node->children !== []) {
                $this->collectEntityIds($node->children, $idsBySource);
            }
        }
    }
}
