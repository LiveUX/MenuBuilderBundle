<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use Knp\Menu\MenuFactory;
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Command\CheckBrokenLinksCommand;
use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\EventListener\MenuCacheDoctrineListener;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class NextLevelFeaturesTest extends TestCase
{
    public function testHierarchicalAndDynamicSourcesExpandAndDescribeCapabilities(): void
    {
        $source = $this->createRichCategorySource();
        $registry = new MenuSourceRegistry([$source]);
        $described = $registry->describeAll();

        self::assertCount(1, $described);
        self::assertTrue($described[0]['hierarchical']);
        self::assertTrue($described[0]['dynamic']);

        $resolver = new SourceEntityUrlResolver($registry);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$resolver]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'dyn_root',
                'type' => 'category',
                'label' => 'All Categories',
                'url' => '/categories',
                'dynamic' => true,
            ],
        ]);

        $renderable = $manager->getRenderableItems('main');
        self::assertCount(1, $renderable);
        self::assertCount(2, $renderable[0]->children);
        self::assertSame('Pens', $renderable[0]->children[0]->label);
        self::assertSame('Notebooks', $renderable[0]->children[1]->label);

        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: $registry,
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $subRes = $controller->resolveSubtree('category', '1', Request::create('/sources/category/subtree/1'));
        self::assertSame(Response::HTTP_OK, $subRes->getStatusCode());
        $subData = json_decode((string) $subRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($subData);
        self::assertIsArray($subData['items']);
        self::assertCount(1, $subData['items']);

        $dynRes = $controller->resolveDynamic('category', Request::create('/sources/category/dynamic'));
        self::assertSame(Response::HTTP_OK, $dynRes->getStatusCode());
        $dynData = json_decode((string) $dynRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($dynData);
        self::assertIsArray($dynData['items']);
        self::assertCount(2, $dynData['items']);
    }

    public function testSyncLabelAndStaleLabelDetector(): void
    {
        $source = $this->createRichCategorySource();
        $registry = new MenuSourceRegistry([$source]);
        $resolver = new SourceEntityUrlResolver($registry);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$resolver]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        $saved = $manager->saveRawTree('main', [
            [
                'id' => 'c1',
                'type' => 'category',
                'entityId' => '1',
                'label' => 'Old Pens Name',
                'url' => '/old',
                'syncLabel' => true,
            ],
            [
                'id' => 'c2',
                'type' => 'category',
                'entityId' => '2',
                'label' => 'Old Notebooks Name',
                'url' => '/old2',
                'syncLabel' => false,
            ],
        ]);

        $stale = $manager->findStaleLabels($saved->items);
        self::assertArrayHasKey('c1', $stale);
        self::assertSame('Pens', $stale['c1']['fresh']);
        self::assertArrayHasKey('c2', $stale);

        $renderable = $manager->getRenderableItems('main');
        self::assertSame('Pens', $renderable[0]->label);
        self::assertSame('Old Notebooks Name', $renderable[1]->label);
    }

    public function testDraftVsPublishedWorkflowAndDiscard(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 600,
        );

        $manager->saveRawTree('main', [
            ['id' => 'live1', 'type' => 'custom', 'label' => 'Live Home', 'url' => '/'],
        ]);

        $etagBefore = $manager->getMenuEtag('main');
        self::assertSame('Live Home', $manager->getRenderableItems('main')[0]->label);

        // Saving draft must NOT touch live menu items or live cache/ETag!
        $draftMenu = $manager->saveRawTree(
            code: 'main',
            rawItems: [
                ['id' => 'draft1', 'type' => 'custom', 'label' => 'Draft Campaign', 'url' => '/campaign'],
            ],
            asDraft: true,
        );

        self::assertSame($etagBefore, $manager->getMenuEtag('main'));
        self::assertSame('Live Home', $manager->getRenderableItems('main')[0]->label);
        $draftItems = $manager->getDraftItems($draftMenu);
        self::assertNotNull($draftItems);
        self::assertSame('Draft Campaign', $draftItems[0]->label);

        // Discarding draft removes metadata['draft'] and keeps live untouched.
        $discarded = $manager->discardDraft('main');
        self::assertNotNull($discarded);
        self::assertNull($manager->getDraftItems($discarded));

        // Saving draft again then publishing promotes draft and clears draft metadata.
        $manager->saveRawTree('main', [['id' => 'draft2', 'type' => 'custom', 'label' => 'New Live', 'url' => '/new']], asDraft: true);
        $published = $manager->saveRawTree('main', [['id' => 'draft2', 'type' => 'custom', 'label' => 'New Live', 'url' => '/new']], asDraft: false);

        self::assertNull($manager->getDraftItems($published));
        self::assertSame('New Live', $manager->getRenderableItems('main')[0]->label);
        self::assertNotSame($etagBefore, $manager->getMenuEtag('main'));
    }

    public function testCloneMenuAssignsFreshIdsAndListsMenus(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $manager->saveRawTree('header', [
            [
                'id' => 'orig_1',
                'type' => 'custom',
                'label' => 'Home',
                'url' => '/',
                'hideOnMobile' => true,
                'children' => [
                    ['id' => 'orig_2', 'type' => 'custom', 'label' => 'Sub', 'url' => '/sub'],
                ],
            ],
        ], name: 'Header TR', locale: 'tr');

        $cloned = $manager->cloneMenu('header', 'tr', 'header', 'en', 'Header EN');
        self::assertSame('en', $cloned->locale);
        self::assertCount(1, $cloned->items);
        self::assertNotSame('orig_1', $cloned->items[0]->id);
        self::assertNotSame('orig_2', $cloned->items[0]->children[0]->id);
        self::assertTrue($cloned->items[0]->hideOnMobile);

        $menus = $manager->listMenus();
        self::assertCount(2, $menus);
        self::assertSame(2, $menus[0]['itemCount']);
    }

    public function testDoctrineCacheListenerInvalidatesByAttributeAndConfigMap(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 600,
        );

        $manager->saveRawTree('main', [['id' => 'm1', 'type' => 'custom', 'label' => 'Main', 'url' => '/']]);
        $manager->saveRawTree('footer', [['id' => 'f1', 'type' => 'custom', 'label' => 'Footer', 'url' => '/f']]);

        $mainEtag1 = $manager->getMenuEtag('main');
        $footerEtag1 = $manager->getMenuEtag('footer');

        $targetedEntity = new #[InvalidatesMenuCache(['main'])] class {};
        $configEntity = new \stdClass();

        $listener = new MenuCacheDoctrineListener($manager, [\stdClass::class => []]);

        // Attribute targeting 'main' only invalidates 'main', NOT 'footer'.
        $listener->handleEntity($targetedEntity);
        self::assertNotSame($mainEtag1, $manager->getMenuEtag('main'));
        self::assertSame($footerEtag1, $manager->getMenuEtag('footer'));

        // Configured entity mapped to [] invalidates ALL stored menus.
        $mainEtag2 = $manager->getMenuEtag('main');
        $listener->handleEntity($configEntity);
        self::assertNotSame($mainEtag2, $manager->getMenuEtag('main'));
        self::assertNotSame($footerEtag1, $manager->getMenuEtag('footer'));
    }

    public function testCheckBrokenLinksCommandDetectsAndFixes(): void
    {
        $source = $this->createRichCategorySource();
        $registry = new MenuSourceRegistry([$source]);
        $resolver = new SourceEntityUrlResolver($registry);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$resolver]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        $manager->saveRawTree('main', [
            ['id' => 'ok', 'type' => 'category', 'entityId' => '1', 'label' => 'Pens', 'url' => '/cat/1'],
            ['id' => 'dead', 'type' => 'category', 'entityId' => '999', 'label' => 'Deleted Cat', 'url' => '/cat/999'],
        ]);

        $tester = new CommandTester(new CheckBrokenLinksCommand($manager));

        // Dry scan returns FAILURE when broken links exist.
        $exitCode = $tester->execute([]);
        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Deleted Cat', $tester->getDisplay());

        // --fix prunes broken node and returns SUCCESS.
        $fixCode = $tester->execute(['--fix' => true]);
        self::assertSame(Command::SUCCESS, $fixCode);
        $remaining = $manager->getMenu('main');
        self::assertNotNull($remaining);
        self::assertCount(1, $remaining->items);
        self::assertSame('ok', $remaining->items[0]->id);

        // Subsequent scan is clean.
        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testStructuralNodesDeviceVisibilityPresetsAndKnpBridge(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $manager->saveRawTree('mega_menu', [
            [
                'id' => 'h1',
                'type' => 'heading',
                'label' => 'Featured',
                'hideOnMobile' => true,
                'children' => [
                    ['id' => 'l1', 'type' => 'custom', 'label' => 'Promo Pens', 'url' => '/promo-pens'],
                    ['id' => 'd1', 'type' => 'divider', 'label' => ''],
                    ['id' => 'l2', 'type' => 'custom', 'label' => 'Desktop Only', 'url' => '/desk', 'hideOnDesktop' => true],
                ],
            ],
        ]);

        $bridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $bridge->createMenu('mega_menu');
        $headingItem = $knpRoot->getChild('h1');
        self::assertNotNull($headingItem);
        self::assertNull($headingItem->getUri());
        self::assertStringContainsString('lmb-nav-heading', (string) $headingItem->getAttribute('class'));
        self::assertStringContainsString('lmb-hide-mobile', (string) $headingItem->getAttribute('class'));

        $dividerItem = $headingItem->getChild('d1');
        self::assertNotNull($dividerItem);
        self::assertNull($dividerItem->getUri());
        self::assertSame('separator', $dividerItem->getAttribute('role'));

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/promo-pens'));
        $ext = new MenuBuilderExtension($manager, $requestStack);

        $templatesDir = \dirname(__DIR__, 3) . '/templates';
        $loader = new FilesystemLoader();
        $loader->addPath($templatesDir, 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension($ext);

        foreach (['navbar', 'mega', 'footer', 'mobile_accordion', 'sitemap'] as $preset) {
            $html = $ext->renderMenu($twig, 'mega_menu', ['preset' => $preset]);
            $decodedHtml = html_entity_decode($html, \ENT_QUOTES | \ENT_HTML5);
            self::assertStringContainsString('Featured', $decodedHtml, sprintf('Preset "%s" should render heading', $preset));
            self::assertStringContainsString('/promo-pens', $decodedHtml, sprintf('Preset "%s" should render link', $preset));
            self::assertStringContainsString('lmb-hide-mobile', $decodedHtml, sprintf('Preset "%s" should render visibility class', $preset));
        }

        self::assertStringStartsWith('lmb-', $ext->getMenuEtag('mega_menu'));
    }

    private function createRichCategorySource(): HierarchicalMenuSourceInterface&DynamicMenuSourceInterface
    {
        return new class implements HierarchicalMenuSourceInterface, DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'category';
            }

            public function getLabel(): string
            {
                return 'Categories';
            }

            public function getBadgeColor(): string
            {
                return '#ec4899';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([
                    new MenuSourceItem('1', 'Pens', '/cat/pens'),
                    new MenuSourceItem('2', 'Notebooks', '/cat/notebooks'),
                ], $page, $limit, false, 2);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                return match ($entityId) {
                    '1' => new MenuSourceItem('1', 'Pens', '/cat/pens'),
                    '2' => new MenuSourceItem('2', 'Notebooks', '/cat/notebooks'),
                    '11' => new MenuSourceItem('11', 'Metal Pens', '/cat/metal-pens'),
                    default => null,
                };
            }

            public function resolveSubtree(string $entityId, int $maxDepth = 3): array
            {
                if ($entityId !== '1') {
                    return [];
                }

                return [
                    new MenuItemNode(
                        id: 'sub_1',
                        type: 'category',
                        label: 'Pens',
                        url: '/cat/pens',
                        entityId: '1',
                        children: [
                            new MenuItemNode(
                                id: 'sub_11',
                                type: 'category',
                                label: 'Metal Pens',
                                url: '/cat/metal-pens',
                                entityId: '11',
                            ),
                        ],
                    ),
                ];
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                if ($parentEntityId === '1') {
                    return [
                        new MenuItemNode(id: 'dyn_11', type: 'category', label: 'Metal Pens', url: '/cat/metal-pens', entityId: '11'),
                    ];
                }

                return [
                    new MenuItemNode(id: 'dyn_1', type: 'category', label: 'Pens', url: '/cat/pens', entityId: '1'),
                    new MenuItemNode(id: 'dyn_2', type: 'category', label: 'Notebooks', url: '/cat/notebooks', entityId: '2'),
                ];
            }
        };
    }
}
