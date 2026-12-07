<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Url;

use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\RouteUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class BatchUrlResolverTest extends TestCase
{
    public function testWarmUpResolvesMultipleEntitiesInSingleBatchCall(): void
    {
        $batchSource = new class implements BatchResolvableMenuSourceInterface {
            public int $batchCalls = 0;
            public int $singleCalls = 0;

            public function getKey(): string
            {
                return 'product';
            }

            public function getLabel(): string
            {
                return 'Products';
            }

            public function getBadgeColor(): string
            {
                return '#10b981';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false, 0);
            }

            public function resolveItem(string $entityId): MenuSourceItem
            {
                ++$this->singleCalls;

                return new MenuSourceItem($entityId, 'Item ' . $entityId, '/single/' . $entityId);
            }

            public function resolveItems(array $entityIds): array
            {
                ++$this->batchCalls;
                $map = [];
                foreach ($entityIds as $id) {
                    if ($id === '999') {
                        continue; // Simulate deleted/unpublished product
                    }
                    $map[$id] = new MenuSourceItem($id, 'Item ' . $id, '/batch/' . $id);
                }

                return $map;
            }
        };

        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$batchSource]));
        $nodes = [
            new MenuItemNode(id: 'n1', type: 'product', label: 'P1', entityId: '10'),
            new MenuItemNode(
                id: 'n2',
                type: 'product',
                label: 'P2',
                entityId: '20',
                children: [
                    new MenuItemNode(id: 'n3', type: 'product', label: 'P3', entityId: '30'),
                    new MenuItemNode(id: 'n4', type: 'product', label: 'Deleted', entityId: '999', url: '/stale-404'),
                ],
            ),
        ];

        $resolver->warmUpForTree($nodes);

        self::assertSame('/batch/10', $resolver->resolve($nodes[0]));
        self::assertSame('/batch/20', $resolver->resolve($nodes[1]));
        self::assertSame('/batch/30', $resolver->resolve($nodes[1]->children[0]));
        self::assertSame(SourceEntityUrlResolver::UNRESOLVED_SENTINEL, $resolver->resolve($nodes[1]->children[1]));
        self::assertSame(1, $batchSource->batchCalls);
        self::assertSame(0, $batchSource->singleCalls);
    }

    public function testSourceEntityResolverOverridesStaleRouteParamsWhenOrderedFirst(): void
    {
        $source = new class implements BatchResolvableMenuSourceInterface {
            public function getKey(): string
            {
                return 'urunler';
            }

            public function getLabel(): string
            {
                return 'Products';
            }

            public function getBadgeColor(): string
            {
                return '#10b981';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false, 0);
            }

            public function resolveItem(string $entityId): MenuSourceItem
            {
                return new MenuSourceItem($entityId, 'Renamed', '/urun/42-fresh-slug');
            }

            public function resolveItems(array $entityIds): array
            {
                return ['42' => new MenuSourceItem('42', 'Renamed', '/urun/42-fresh-slug')];
            }
        };

        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/urun/42-stale-old-slug');

        $chain = new ChainUrlResolver([
            new SourceEntityUrlResolver(new MenuSourceRegistry([$source])),
            new RouteUrlResolver($urlGen),
        ]);

        $node = new MenuItemNode(
            id: 'n1',
            type: 'urunler',
            label: 'Product',
            url: '/urun/42-stale-old-slug',
            route: 'site_katalog_promosyon_urun',
            routeParams: ['id' => 42, 'slug' => 'stale-old-slug'],
            entityId: '42',
        );

        $chain->warmUpForTree([$node]);
        self::assertSame('/urun/42-fresh-slug', $chain->resolve($node));
    }
}
