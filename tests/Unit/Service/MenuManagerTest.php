<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Event\MenuBeforeSaveEvent;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class MenuManagerTest extends TestCase
{
    public function testSaveAndRenderResolvesDynamicEntityUrlAndFiltersHiddenItems(): void
    {
        $fakeProductSource = new class implements MenuSourceInterface {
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

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                return $entityId === '42'
                    ? new MenuSourceItem('42', 'Metal Pen', '/product/metal-pen-updated')
                    : null;
            }
        };

        $registry = new MenuSourceRegistry([$fakeProductSource]);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: new MenuSecurityChecker(),
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'p1',
                'type' => 'product',
                'entityId' => '42',
                'label' => 'Metal Pen',
                'url' => '/product/old-slug',
                'visible' => true,
            ],
            [
                'id' => 'p_deleted',
                'type' => 'product',
                'entityId' => '404',
                'label' => 'Deleted Product',
                'url' => '/product/deleted-404',
                'visible' => true,
            ],
            [
                'id' => 'p2',
                'type' => 'custom',
                'label' => 'Draft Item',
                'url' => '/draft',
                'visible' => false,
            ],
        ]);

        $renderable = $manager->getRenderableItems('main');

        self::assertCount(1, $renderable);
        self::assertSame('/product/metal-pen-updated', $renderable[0]->url);
        self::assertSame('Metal Pen', $renderable[0]->label);
    }

    public function testRenderFallsBackToGlobalLocaleWhenLocalizedMenuMissing(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );

        $manager->saveRawTree('footer', [
            ['id' => 'f1', 'type' => 'custom', 'label' => 'Privacy', 'url' => '/privacy', 'visible' => true],
        ], locale: null);

        $items = $manager->getRenderableItems('footer', 'tr');
        self::assertCount(1, $items);
        self::assertSame('Privacy', $items[0]->label);
    }

    public function testUpdatingGlobalMenuInvalidatesLocalizedFallbackCacheAndAvoidsKeyCollision(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
            cache: new ArrayAdapter(),
            cacheTtl: 3600,
        );

        $manager->saveRawTree('main-menu', [
            ['id' => 'm1', 'type' => 'custom', 'label' => 'Old Title', 'url' => '/old'],
        ], locale: null);
        $manager->saveRawTree('main_menu', [
            ['id' => 'u1', 'type' => 'custom', 'label' => 'Underscore Menu', 'url' => '/under'],
        ], locale: null);

        // Warm 'tr' fallback cache AND verify 'main-menu' vs 'main_menu' never collide
        self::assertSame('Old Title', $manager->getRenderableItems('main-menu', 'tr')[0]->label);
        self::assertSame('Underscore Menu', $manager->getRenderableItems('main_menu', 'tr')[0]->label);

        // Update global 'main-menu' (locale: null) -> 'tr' fallback cache must immediately reflect new title
        $manager->saveRawTree('main-menu', [
            ['id' => 'm1', 'type' => 'custom', 'label' => 'New Title', 'url' => '/new'],
        ], locale: null);

        self::assertSame('New Title', $manager->getRenderableItems('main-menu', 'tr')[0]->label);
    }

    public function testRevalidatesMenuIfBeforeSaveEventListenerMutatesIt(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MenuBeforeSaveEvent::class, static function (MenuBeforeSaveEvent $event): void {
            $event->setMenu($event->getMenu()->withItems([
                new MenuItemNode(id: 'evil', type: 'custom', label: 'Injected', url: 'javascript:alert(1)'),
            ]));
        });

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
            eventDispatcher: $dispatcher,
        );

        $this->expectException(InvalidMenuTreeException::class);
        $manager->saveRawTree('main', [
            ['id' => 'ok', 'type' => 'custom', 'label' => 'Safe', 'url' => '/'],
        ]);
    }

    public function testHiddenBranchDoesNotTriggerEntityUrlResolution(): void
    {
        $spySource = new class implements BatchResolvableMenuSourceInterface {
            public int $resolveCalls = 0;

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

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                ++$this->resolveCalls;

                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                ++$this->resolveCalls;

                return [];
            }
        };

        $registry = new MenuSourceRegistry([$spySource]);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: new MenuSecurityChecker(),
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'hidden_cat',
                'type' => 'custom',
                'label' => 'Hidden Category',
                'url' => '/hidden',
                'visible' => false,
                'children' => [
                    ['id' => 'hidden_prod', 'type' => 'product', 'entityId' => '99', 'label' => 'Hidden Product', 'url' => '/p/99', 'visible' => true],
                ],
            ],
        ]);

        $items = $manager->getRenderableItems('main');

        self::assertCount(0, $items);
        self::assertSame(0, $spySource->resolveCalls);
    }
}
