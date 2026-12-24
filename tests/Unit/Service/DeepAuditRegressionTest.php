<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\Persistence\Proxy;
use Knp\Menu\MenuFactory;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;
use LiveUX\MenuBuilderBundle\Bridge\FileManager\FileManagerBridge;
use LiveUX\MenuBuilderBundle\Bridge\FileManager\MenuBuilderAssetUsageChecker;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\LiveUXKnpMenuProvider;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\IconNameHelper;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\MenuIconFinder;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\UxIconProvider;
use LiveUX\MenuBuilderBundle\Command\ExportMenuCommand;
use LiveUX\MenuBuilderBundle\Command\ImportMenuCommand;
use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\MenuBuilderBundle\DependencyInjection\Compiler\LiveUXProfilerHubPass;
use LiveUX\MenuBuilderBundle\DependencyInjection\Compiler\MenuSourcePass;
use LiveUX\MenuBuilderBundle\DependencyInjection\Configuration;
use LiveUX\MenuBuilderBundle\EventListener\MenuCacheDoctrineListener;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Exception\MenuAlreadyExistsException;
use LiveUX\MenuBuilderBundle\Exception\MenuVersionConflictException;
use LiveUX\MenuBuilderBundle\Form\MenuBuilderType;
use LiveUX\MenuBuilderBundle\MenuBuilderBundle;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuExpressionEvaluator;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\AbstractDoctrineMenuSource;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Source\RouteMenuSource;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\Components\MenuBuilderComponent;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\RouteUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\Icons\IconRendererInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class DeepAuditRegressionTest extends TestCase
{
    public function testUxIconProviderDomAllowlistBlocksSvgXssVectorsAndHandlesAliasesAndViewBoxOffsets(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturn('<svg><path d="M0 0"/></svg>');

        $maliciousBody = '<path d="M1 1h10"/>'
            . '<animate onbegin="alert(1)" attributeName="x" dur="1s"/>'
            . '<set attributeName="href" to="javascript:alert(2)"/>'
            . '<use href="data:image/svg+xml;base64,PHN2Zy8+"/>'
            . '<style>body{background:url(javascript:alert(3))}</style>'
            . '<foreignObject><iframe src="https://evil.test"></iframe></foreignObject>'
            . '<rect onclick="alert(4)" fill="url(https://evil.test/x.svg#a)" width="10" height="10"/>';

        $requests = 0;
        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($maliciousBody, &$requests): MockResponse {
            ++$requests;
            if (str_contains($url, '/search?')) {
                return new MockResponse(json_encode([
                    'icons' => ['lucide:xss', 'lucide:alias2'],
                    'total' => 2,
                ], \JSON_THROW_ON_ERROR));
            }

            if (str_contains($url, '/lucide.json')) {
                return new MockResponse(json_encode([
                    'prefix' => 'lucide',
                    'width' => 24,
                    'height' => 24,
                    'icons' => [
                        'xss' => ['body' => $maliciousBody],
                        'base' => ['body' => '<circle cx="12" cy="12" r="8"/>', 'left' => 2, 'top' => 4, 'width' => 20, 'height' => 20],
                    ],
                    'aliases' => [
                        'alias1' => ['parent' => 'base'],
                        'alias2' => ['parent' => 'alias1'],
                    ],
                ], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse('', ['http_code' => 404]);
        });

        $iconDir = sys_get_temp_dir() . '/lmb_audit_icons_' . bin2hex(random_bytes(4));
        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $iconDir,
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
            remoteSearchEnabled: true,
            remotePrefixes: ['lucide'],
            allowLock: true,
        );

        $result = $provider->searchRemote('test', null, 10);
        self::assertCount(2, $result['items']);

        $byName = [];
        foreach ($result['items'] as $item) {
            $byName[$item['name']] = $item['svg'];
        }

        // XSS vectors must be stripped while safe geometric primitives survive
        $xssSvg = $byName['lucide:xss'];
        self::assertStringContainsString('<path d="M1 1h10"/>', $xssSvg);
        self::assertStringNotContainsString('animate', $xssSvg);
        self::assertStringNotContainsString('onbegin', $xssSvg);
        self::assertStringNotContainsString('<set', $xssSvg);
        self::assertStringNotContainsString('<use', $xssSvg);
        self::assertStringNotContainsString('<style', $xssSvg);
        self::assertStringNotContainsString('foreignObject', $xssSvg);
        self::assertStringNotContainsString('onclick', $xssSvg);
        self::assertStringNotContainsString('evil.test', $xssSvg);

        // Multi-hop alias (alias2 -> alias1 -> base) resolves with left/top viewBox offsets
        $aliasSvg = $byName['lucide:alias2'];
        self::assertStringContainsString('viewBox="2 4 20 20"', $aliasSvg);
        self::assertStringContainsString('<circle cx="12" cy="12" r="8"/>', $aliasSvg);

        // Prefix outside allowlist must be rejected for locking without making HTTP requests
        $requestsBefore = $requests;
        $lockResult = $provider->lockIcon('untrusted:skull');
        self::assertFalse($lockResult['locked']);
        self::assertSame($requestsBefore, $requests);

        // Prefix outside allowlist in search must return empty without outbound HTTP call
        $blocked = $provider->searchRemote('home', 'untrusted', 10);
        self::assertSame([], $blocked['items']);
        self::assertSame($requestsBefore, $requests);
    }

    public function testUxIconProviderDoesNotCacheTransientHttpErrors(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $calls = 0;
        $httpClient = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;
            if ($calls === 1) {
                return new MockResponse('upstream down', ['http_code' => 503]);
            }

            return new MockResponse(json_encode([
                'icons' => ['lucide:home'],
                'total' => 1,
            ], \JSON_THROW_ON_ERROR));
        });

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: sys_get_temp_dir() . '/lmb_audit_err_' . bin2hex(random_bytes(4)),
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
            remoteSearchEnabled: true,
            remotePrefixes: ['lucide'],
            allowLock: false,
        );

        $first = $provider->searchRemote('home', 'lucide', 10);
        self::assertSame([], $first['items']);

        // Second call must retry (not stick to a cached empty result for 1 hour)
        $second = $provider->searchRemote('home', 'lucide', 10);
        self::assertSame(1, $second['total']);
        self::assertGreaterThanOrEqual(2, $calls);
    }

    public function testTreeSerializerNodeCapAndPrototypePollutionStripping(): void
    {
        $serializer = new TreeSerializer();

        // Prototype-pollution keys stripped from routeParams, attributes, extra
        $nodes = $serializer->denormalizeItems([
            [
                'id' => 'safe_1',
                'type' => 'custom',
                'label' => 'Test',
                'url' => '/test',
                'routeParams' => ['__proto__' => 'bad', 'slug' => 'ok'],
                'attributes' => ['constructor' => 'bad', 'data-track' => 'yes'],
                'extra' => ['prototype' => 'bad', 'description' => str_repeat('x', 400)],
            ],
        ]);

        self::assertSame(['slug' => 'ok'], $nodes[0]->routeParams);
        self::assertSame(['data-track' => 'yes'], $nodes[0]->attributes);
        self::assertArrayNotHasKey('prototype', $nodes[0]->extra);
        self::assertIsString($nodes[0]->extra['description']);
        self::assertSame(400, strlen($nodes[0]->extra['description']));

        // Oversized payload triggers node cap before allocating unbounded trees
        $oversized = [];
        for ($i = 0; $i <= 1005; ++$i) {
            $oversized[] = ['id' => 'n_' . $i, 'type' => 'custom', 'label' => 'L', 'url' => '/'];
        }

        $this->expectException(InvalidMenuTreeException::class);
        $serializer->denormalizeItems($oversized);
    }

    public function testTreeValidatorHardenedRules(): void
    {
        $validator = new TreeValidator();

        // 1. Backslash open-redirect vectors blocked
        self::assertFalse(TreeValidator::isSafeUrl('/\\evil.com'));
        self::assertFalse(TreeValidator::isSafeUrl('\\/evil.com'));
        self::assertFalse(TreeValidator::isSafeUrl('//evil.com'));
        self::assertTrue(TreeValidator::isSafeUrl('/safe/path'));
        self::assertTrue(TreeValidator::isSafeUrl('https://example.com/a'));

        // 2. Divider with children rejected
        try {
            $validator->validate([
                new MenuItemNode(
                    id: 'div1',
                    type: 'divider',
                    label: '',
                    children: [new MenuItemNode(id: 'c1', type: 'custom', label: 'Child', url: '/c')],
                ),
            ], 4);
            self::fail('Expected divider with children to fail validation.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('Divider', $e->getMessage());
        }

        // 3. Invalid calendar date (Feb 31) rejected
        try {
            $validator->validate([
                new MenuItemNode(id: 'cal1', type: 'custom', label: 'Bad Date', url: '/x', visibleFrom: '2026-02-31'),
            ], 4);
            self::fail('Expected invalid calendar date to fail validation.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('Invalid calendar date', $e->getMessage());
        }

        // 4. 5-character hex badgeColor rejected
        try {
            $validator->validate([
                new MenuItemNode(id: 'hex1', type: 'custom', label: 'Hex', url: '/x', badgeColor: '#12345'),
            ], 4);
            self::fail('Expected 5-char hex badgeColor to fail validation.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('badgeColor', $e->getMessage());
        }

        // 5. Trailing newline PCRE `$` bypass rejected on node ID
        try {
            $validator->validate([
                new MenuItemNode(id: "ok\n", type: 'custom', label: 'NL', url: '/x'),
            ], 4);
            self::fail('Expected trailing newline in node ID to fail validation.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('Menu item id must be', $e->getMessage());
        }
    }

    public function testDynamicExpansionRespectsMaxDepthAndSanitizesSourceUrlsAndPreservesDraftOnPrune(): void
    {
        $source = new class implements HierarchicalMenuSourceInterface {
            public function getKey(): string
            {
                return 'cat';
            }

            public function getLabel(): string
            {
                return 'Kategoriler';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], 0, 1, false);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId === '1') {
                    return new MenuSourceItem('1', 'Ana Kategori', '/\\evil.com/phish', 'cat');
                }

                return null;
            }

            public function resolveSubtree(string $entityId, int $maxDepth = 3): array
            {
                return [
                    new MenuItemNode(
                        id: 'dyn_sub_1',
                        type: 'cat',
                        entityId: '10',
                        label: 'Alt 1',
                        url: '/alt-1',
                        children: [
                            new MenuItemNode(id: 'dyn_sub_2', type: 'cat', entityId: '11', label: 'Alt 2', url: '/alt-2'),
                        ],
                    ),
                ];
            }
        };

        $registry = new MenuSourceRegistry([$source]);
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        // Save dynamic node at depth 2 with maxDepth=2 -> must NOT expand deeper than maxDepth!
        $manager->saveRawTree('depth_test', [
            [
                'id' => 'lvl1',
                'type' => 'custom',
                'label' => 'Root',
                'url' => '/root',
                'children' => [
                    [
                        'id' => 'lvl2_dyn',
                        'type' => 'cat',
                        'entityId' => '1',
                        'label' => 'Dynamic At Ceiling',
                        'url' => '/fallback',
                        'dynamic' => true,
                    ],
                ],
            ],
        ], maxDepth: 2);

        $resolved = $manager->getRenderableItems('depth_test');
        self::assertCount(1, $resolved);
        self::assertCount(1, $resolved[0]->children);
        $dynNode = $resolved[0]->children[0];
        // Depth ceiling enforced: no children expanded at depth 2 when maxDepth=2
        self::assertSame([], $dynNode->children);
        // Backslash open-redirect from custom source sanitized to '#'
        self::assertSame('#', $dynNode->url);

        // Verify hasMenu + reset() memory cache invalidation
        self::assertTrue($manager->hasMenu('depth_test'));
        self::assertFalse($manager->hasMenu('missing_menu'));
        $manager->reset();
        self::assertTrue($manager->hasMenu('depth_test'));

        // Verify pruneBrokenNodes preserves unpublished server draft metadata!
        $manager->saveRawTree('prune_draft', [
            ['id' => 'ok', 'type' => 'custom', 'label' => 'Ok', 'url' => '/ok'],
            ['id' => 'dead', 'type' => 'cat', 'entityId' => '999', 'label' => 'Deleted', 'url' => '/deleted'],
        ]);
        $manager->saveRawTree('prune_draft', [
            ['id' => 'draft_only', 'type' => 'custom', 'label' => 'Draft Work', 'url' => '/draft'],
        ], asDraft: true);

        $existingPrune = $manager->getMenu('prune_draft');
        self::assertNotNull($existingPrune);
        $inspect = $manager->inspectNodes($existingPrune->items);
        self::assertSame(['dead'], $inspect['brokenIds']);

        $removed = $manager->pruneBrokenNodes('prune_draft', null, $inspect['brokenIds']);
        self::assertSame(1, $removed);

        $reloaded = $manager->getMenu('prune_draft');
        self::assertNotNull($reloaded);
        self::assertArrayHasKey('draft', $reloaded->metadata);
        self::assertCount(1, $reloaded->items);
        self::assertSame('ok', $reloaded->items[0]->id);
    }

    public function testDoctrineCacheListenerUnwrapsProxyAndInvalidates(): void
    {
        $cache = new ArrayAdapter();
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
        );

        $manager->saveRawTree('main', [
            ['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
        ]);
        // Warm cache
        $manager->getRenderableItems('main');

        // Anonymous Doctrine Proxy subclass of an entity carrying #[InvalidatesMenuCache(['main'])]
        $proxy = new class extends DummyCachedEntity implements Proxy {
            public function __load(): void
            {
            }

            public function __isInitialized(): bool
            {
                return true;
            }
        };

        $listener = new MenuCacheDoctrineListener($manager);
        $listener->handleEntity($proxy);

        // Cache was cleanly invalidated and still resolves cleanly
        $after = $manager->getRenderableItems('main');
        self::assertCount(1, $after);
    }

    public function testKnpBridgeAndTwigExtensionHardening(): void
    {
        $authAllow = $this->createStub(AuthorizationCheckerInterface::class);
        $authAllow->method('isGranted')->willReturn(true);
        $evaluator = new MenuExpressionEvaluator($authAllow);

        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker($authAllow, '', null, $evaluator),
        );
        $storage->save(new MenuDefinition(
            code: 'knp_test',
            name: 'Knp Test',
            items: [
                new MenuItemNode(
                    id: 'n1',
                    type: 'custom',
                    label: 'Injected Attrs',
                    url: '/ok',
                    target: '_blank',
                    attributes: [
                        'data-safe' => '1',
                        'data-bad" onclick="alert(1)' => 'xss',
                        'rel' => 'NoOpener nofollow',
                    ],
                ),
            ],
        ));

        $bridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $bridge->createMenu('knp_test');

        $child = $knpRoot->getChild('n1');
        self::assertNotNull($child);
        self::assertSame('1', $child->getLinkAttribute('data-safe'));
        self::assertNull($child->getLinkAttribute('data-bad" onclick="alert(1)'));
        // Case-insensitive rel dedup avoids duplicate noopener
        $rel = $child->getLinkAttribute('rel');
        self::assertIsString($rel);
        self::assertSame(1, substr_count(strtolower($rel), 'noopener'));
        self::assertStringContainsString('noreferrer', strtolower($rel));

        // Twig extension: renderIcon strips event handler attributes; isNodeActive handles root absolute URL + query disambiguation
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://shop.example.com/?tab=sale'));
        $ext = new MenuBuilderExtension($manager, $requestStack);

        $iconHtml = $ext->renderIcon('fa-solid fa-star', ['class' => 'my-ic', 'onclick' => 'alert(1)', 'aria-label' => 'Star']);
        self::assertStringContainsString('fa-solid fa-star my-ic', $iconHtml);
        self::assertStringContainsString('aria-label="Star"', $iconHtml);
        self::assertStringNotContainsString('onclick', $iconHtml);

        $homeNode = new MenuItemNode(id: 'h', type: 'custom', label: 'Home', url: 'https://shop.example.com');
        $saleNode = new MenuItemNode(id: 's', type: 'custom', label: 'Sale', url: '/?tab=sale');
        $newNode = new MenuItemNode(id: 'n', type: 'custom', label: 'New', url: '/?tab=new');
        self::assertTrue($ext->isNodeActive($homeNode));
        self::assertTrue($ext->isNodeActive($saleNode));
        self::assertFalse($ext->isNodeActive($newNode));

        // Mega preset: ignores boolean megaColumns: true, blocks /\evil.com banner, renders subheading children
        $storage->save(new MenuDefinition(
            code: 'mega_hard',
            name: 'Mega Hardened',
            items: [
                new MenuItemNode(
                    id: 'm1',
                    type: 'custom',
                    label: 'Katalog',
                    url: '/katalog',
                    extra: [
                        'megaColumns' => true,
                        'bannerImage' => '/\\evil.com/x.png',
                    ],
                    children: [
                        new MenuItemNode(
                            id: 'col_h',
                            type: 'heading',
                            label: 'Sütun Başlık',
                            children: [
                                new MenuItemNode(
                                    id: 'sub_h',
                                    type: 'heading',
                                    label: 'Alt Grup',
                                    children: [
                                        new MenuItemNode(id: 'leaf', type: 'custom', label: 'Derin Ürün', url: '/derin'),
                                    ],
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension($ext);

        $megaHtml = $ext->renderMenu($twig, 'mega_hard', ['preset' => 'mega']);
        self::assertStringNotContainsString('lmb-mega-cols-', $megaHtml);
        self::assertStringNotContainsString('evil.com', $megaHtml);
        self::assertStringNotContainsString('lmb-mega-banner', $megaHtml);
        self::assertStringContainsString('Derin Ürün', $megaHtml);
    }

    public function testComponentSecurityAndFormModeIsolation(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $manager->saveRawTree('main', [
            ['id' => 'live1', 'type' => 'custom', 'label' => 'Live Item', 'url' => '/live'],
        ]);
        $manager->saveRawTree('main', [
            ['id' => 'draft1', 'type' => 'custom', 'label' => 'Server Draft Item', 'url' => '/draft'],
        ], asDraft: true);

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(false);

        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/_liveux/menu-builder/save');

        $deniedComponent = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: new TreeSerializer(),
            urlGenerator: $urlGen,
            securityChecker: new MenuSecurityChecker($authChecker, 'ROLE_ADMIN'),
        );
        self::assertFalse($deniedComponent->canEdit());

        $formComponent = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: new TreeSerializer(),
            urlGenerator: $urlGen,
            configuredLocales: ['tr', 'en'],
        );
        $formComponent->code = 'main';
        $formComponent->inputName = 'form[menu]';
        $formComponent->initialJson = json_encode([
            ['id' => 'form1', 'type' => 'custom', 'label' => 'Form Item', 'url' => '/form'],
        ], \JSON_THROW_ON_ERROR);

        $formMenu = $formComponent->getMenu();
        self::assertTrue($formComponent->isFormMode());
        self::assertSame('', $formComponent->getSaveUrl());
        self::assertSame('', $formComponent->getRevisionsUrl($formMenu));
        self::assertSame([], $formComponent->getLocaleSummaries($formMenu));
        self::assertFalse($formComponent->hasDraft($formMenu));
        $editorItems = $formComponent->getEditorItems($formMenu);
        self::assertCount(1, $editorItems);
        self::assertSame('Form Item', $editorItems[0]->label);
    }

    public function testCliExportAndImportHardeningAndCompilerPassNegativePriority(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $manager->saveRawTree('cli_test', [
            ['id' => 'tag1', 'type' => 'custom', 'label' => '<info>Special</info> Label', 'url' => '/special'],
        ]);

        // Export to stdout preserves <info> verbatim (OUTPUT_RAW) and omits internal metadata by default
        $exportTester = new CommandTester(new ExportMenuCommand($manager));
        self::assertSame(Command::SUCCESS, $exportTester->execute(['code' => 'cli_test']));
        $exportedJson = $exportTester->getDisplay();
        $decoded = json_decode($exportedJson, true, 32, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayNotHasKey('metadata', $decoded);
        self::assertIsArray($decoded['items']);
        self::assertIsArray($decoded['items'][0]);
        self::assertSame('<info>Special</info> Label', $decoded['items'][0]['label']);

        // Export refuses to overwrite existing file without --force
        $tmpFile = sys_get_temp_dir() . '/lmb_export_test_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmpFile, 'existing');
        try {
            self::assertSame(Command::FAILURE, $exportTester->execute(['code' => 'cli_test', '--output' => $tmpFile]));
            self::assertSame('existing', file_get_contents($tmpFile));

            self::assertSame(Command::SUCCESS, $exportTester->execute(['code' => 'cli_test', '--output' => $tmpFile, '--force' => true]));
            self::assertStringContainsString('cli_test', (string) file_get_contents($tmpFile));
        } finally {
            @unlink($tmpFile);
        }

        // Import rejects stream wrappers and missing "items" array (never wipes existing menu)
        $importTester = new CommandTester(new ImportMenuCommand($manager));
        self::assertSame(Command::FAILURE, $importTester->execute(['file' => 'phar:///tmp/evil.phar']));

        $missingItemsFile = sys_get_temp_dir() . '/lmb_import_missing_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($missingItemsFile, '{"code":"cli_test"}');
        try {
            self::assertSame(Command::FAILURE, $importTester->execute(['file' => $missingItemsFile]));
            // Existing menu remains untouched!
            $untouched = $manager->getMenu('cli_test');
            self::assertNotNull($untouched);
            self::assertCount(1, $untouched->items);
        } finally {
            @unlink($missingItemsFile);
        }

        // MenuSourcePass preserves explicit negative priority (-20) over autoconfigured implicit tag []
        $container = new ContainerBuilder();
        $lowDef = new Definition(\stdClass::class);
        $lowDef->addTag(MenuSourcePass::TAG, []);
        $lowDef->addTag(MenuSourcePass::TAG, ['priority' => -20]);
        $container->setDefinition('source.low', $lowDef);

        (new MenuSourcePass())->process($container);
        $tags = $container->getDefinition('source.low')->getTag(MenuSourcePass::TAG);
        self::assertCount(1, $tags);
        self::assertSame(['priority' => -20], $tags[0]);
    }

    public function testRound9ExpressionSandboxAndAuthExceptionFailClosedAndDateBoundary(): void
    {
        $evaluator = new MenuExpressionEvaluator();
        if ($evaluator->isAvailable()) {
            // AST allowlist blocks constant(), matches (ReDoS), and property/method access (GetAttrNode)
            foreach ([
                "constant('PHP_VERSION') != ''",
                "locale matches '/(a+)+$/'",
                'is_authenticated and user.getRoles()',
            ] as $dangerousExpr) {
                self::assertFalse($evaluator->evaluate($dangerousExpr), sprintf('Dangerous expression "%s" must evaluate false', $dangerousExpr));
                try {
                    $evaluator->validateExpression($dangerousExpr);
                    self::fail(sprintf('Dangerous expression "%s" must fail save-time AST validation', $dangerousExpr));
                } catch (InvalidMenuTreeException) {
                    // Expected
                }
            }

            // Safe expression passes validation
            $evaluator->validateExpression("is_granted('ROLE_VIP') and locale == 'tr'");
        }

        // AuthorizationChecker throwing AuthenticationCredentialsNotFoundException (e.g. 404 page without firewall) must fail closed
        $throwingAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $throwingAuth->method('isGranted')->willThrowException(new AuthenticationCredentialsNotFoundException('No token'));

        $checker = new MenuSecurityChecker($throwingAuth, 'ROLE_ADMIN', null, $evaluator);
        self::assertFalse($checker->canEdit());

        $roleNode = new MenuItemNode(id: 'r1', type: 'custom', label: 'Admin', url: '/admin', roles: ['ROLE_ADMIN']);
        self::assertFalse($checker->canViewNode($roleNode));

        $guestNode = new MenuItemNode(id: 'g1', type: 'custom', label: 'Login', url: '/login', roles: ['IS_GUEST']);
        self::assertTrue($checker->canViewNode($guestNode));

        // Date-only visibleUntil stays visible until 23:59:59 of that date
        $scheduled = new MenuItemNode(id: 's1', type: 'custom', label: 'Promo', url: '/p', visibleUntil: '2026-06-15');
        self::assertTrue($checker->canViewNode($scheduled, new \DateTimeImmutable('2026-06-15 18:30:00')));
        self::assertFalse($checker->canViewNode($scheduled, new \DateTimeImmutable('2026-06-16 00:00:01')));
    }

    public function testRound9OptimisticLockingEmptyMenuDraftCloneAndChildFirstBreadcrumb(): void
    {
        $authAllow = $this->createStub(AuthorizationCheckerInterface::class);
        $authAllow->method('isGranted')->willReturn(true);
        $evaluator = new MenuExpressionEvaluator($authAllow);

        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker($authAllow, '', null, $evaluator),
        );

        // Save non-empty menu, then empty it -> stale version from before emptying MUST still trigger conflict!
        $v1 = $manager->saveRawTree('opt_lock', [['id' => 'a', 'type' => 'custom', 'label' => 'A', 'url' => '/a']]);
        $manager->saveRawTree('opt_lock', [], forceOverwrite: true);

        try {
            $manager->saveRawTree('opt_lock', [['id' => 'b', 'type' => 'custom', 'label' => 'B', 'url' => '/b']], expectedVersion: $v1->getVersionHash());
            self::fail('Expected MenuVersionConflictException even when current menu is empty.');
        } catch (MenuVersionConflictException) {
            // Expected
        }

        // Cloning from a draft-only locale falls back to draft items instead of returning []
        $manager->saveRawTree('multi', [['id' => 'd1', 'type' => 'custom', 'label' => 'Draft Root', 'url' => '/d']], locale: 'tr', asDraft: true);
        $cloned = $manager->getClonedRawItems('multi', 'tr');
        self::assertCount(1, $cloned);
        self::assertSame('Draft Root', $cloned[0]['label']);

        // Breadcrumb recurses into children first so /products?category=pens beats parent /products
        $manager->saveRawTree('crumb', [
            [
                'id' => 'p',
                'type' => 'custom',
                'label' => 'Products',
                'url' => '/products',
                'children' => [
                    ['id' => 'c', 'type' => 'custom', 'label' => 'Pens', 'url' => '/products?category=pens'],
                ],
            ],
            ['id' => 'm', 'type' => 'custom', 'label' => 'Contact', 'url' => 'mailto:hi@example.com'],
        ]);

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://example.com/products?category=pens'));
        $ext = new MenuBuilderExtension($manager, $requestStack);
        $trail = $ext->getBreadcrumb('crumb');
        self::assertCount(2, $trail);
        self::assertSame('Products', $trail[0]->label);
        self::assertSame('Pens', $trail[1]->label);

        $jsonLd = $ext->renderBreadcrumbJsonLd('crumb');
        self::assertStringContainsString('"name":"Pens"', $jsonLd);
        self::assertStringNotContainsString('mailto:', $jsonLd);
    }

    public function testRound9ApiControllerCsrfSmugglingNonListItemsAndQueryArrays(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
        );

        // Simple-request Content-Type smuggling blocked (415)
        $smuggled = Request::create('/save', 'POST', content: '{"code":"main","items":[]}');
        $smuggled->headers->set('Content-Type', 'text/plain; x=application/json');
        self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $controller->save($smuggled)->getStatusCode());

        // Cross-site Fetch Metadata blocked (403)
        $crossSite = Request::create('/save', 'POST', content: '{"code":"main","items":[]}');
        $crossSite->headers->set('Content-Type', 'application/json');
        $crossSite->headers->set('Sec-Fetch-Site', 'cross-site');
        self::assertSame(Response::HTTP_FORBIDDEN, $controller->save($crossSite)->getStatusCode());

        // Associative (non-list) items rejected (400) so corrupt JSON cannot wipe menus
        $assoc = Request::create('/save', 'POST', content: '{"code":"main","items":{"bad":"obj"}}');
        $assoc->headers->set('Content-Type', 'application/json');
        self::assertSame(Response::HTTP_BAD_REQUEST, $controller->save($assoc)->getStatusCode());

        // Array query parameter (?locale[]=tr) handled safely without Symfony BadRequestException
        $loadRes = $controller->loadMenu('main', Request::create('/load/main?locale[]=tr'));
        self::assertSame(Response::HTTP_OK, $loadRes->getStatusCode());
        $loadData = json_decode((string) $loadRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($loadData);
        self::assertSame(4, $loadData['maxDepth']);

        // discardDraft returns brokenIds & staleLabels
        $discardReq = Request::create('/save', 'POST', content: '{"code":"main","discardDraft":true}');
        $discardReq->headers->set('Content-Type', 'application/json');
        $discardRes = $controller->save($discardReq);
        self::assertSame(Response::HTTP_OK, $discardRes->getStatusCode());
        $discardData = json_decode((string) $discardRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($discardData);
        self::assertArrayHasKey('brokenIds', $discardData);
        self::assertArrayHasKey('staleLabels', $discardData);
    }

    public function testRound9UxIconProviderCleanDomIdPrefixAliasFlipAndOversizedStream(): void
    {
        $rendererCalls = 0;
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturnCallback(static function () use (&$rendererCalls): string {
            ++$rendererCalls;

            return '<svg><path d="M0 0"/></svg>';
        });

        $httpClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode([
                    'icons' => ['lucide:clipped', 'lucide:flipped'],
                    'total' => 2,
                ], \JSON_THROW_ON_ERROR));
            }
            if (str_contains($url, 'icons=huge')) {
                // Chunked response exceeding MAX_SINGLE_RESPONSE_BYTES without Content-Length header
                return new MockResponse(str_repeat('x', 300000));
            }

            return new MockResponse(json_encode([
                'width' => 24,
                'height' => 24,
                'icons' => [
                    'clipped' => [
                        'body' => '<defs><clipPath id="clip0"><rect width="24" height="24"/></clipPath></defs><g xmlns:xlink="http://www.w3.org/1999/xlink" clip-path="url(#clip0)"><path d="M1 1h5"/></g>',
                    ],
                    'arrow-left' => [
                        'body' => '<path d="M19 12H5"/>',
                    ],
                ],
                'aliases' => [
                    'flipped' => ['parent' => 'arrow-left', 'hFlip' => true],
                ],
            ], \JSON_THROW_ON_ERROR));
        });

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: sys_get_temp_dir() . '/lmb_r9_icons_' . bin2hex(random_bytes(4)),
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
            remoteSearchEnabled: true,
            remotePrefixes: ['lucide'],
            allowLock: true,
        );

        $search = $provider->searchRemote('cl', 'lucide', 10);
        self::assertCount(2, $search['items']);
        $byName = [];
        foreach ($search['items'] as $entry) {
            $byName[$entry['name']] = $entry['svg'];
        }

        // Foreign xmlns:xlink stripped, clipPath canonical case preserved, id & url(#...) prefixed
        $clippedSvg = $byName['lucide:clipped'];
        self::assertStringNotContainsString('xmlns:xlink', $clippedSvg);
        self::assertStringContainsString('<clipPath id="lmb_', $clippedSvg);
        self::assertStringContainsString('clip-path="url(#lmb_', $clippedSvg);

        // Alias hFlip wrapped in transform group
        $flippedSvg = $byName['lucide:flipped'];
        self::assertStringContainsString('scale(-1 1)', $flippedSvg);

        // Oversized stream rejected safely without crashing
        self::assertFalse($provider->lockIcon('lucide:huge')['locked']);

        // Disallowed remote prefix & CSS icon prefix do NOT invoke IconRendererInterface
        $before = $rendererCalls;
        self::assertSame('', $provider->render('untrusted:icon'));
        self::assertSame('', $provider->render('fa-home'));
        self::assertSame($before, $rendererCalls);
    }

    public function testRound9FormTypeIcuSafeErrorAndKnpProviderInvalidLocaleAndRedactedExpression(): void
    {
        $factory = Forms::createFormFactoryBuilder()->getFormFactory();
        $form = $factory->create(MenuBuilderType::class, null, ['return_type' => 'array']);
        // Associative JSON object rejected cleanly
        $form->submit('{"not":"a-list"}');
        self::assertFalse($form->isValid());

        $authAllow = $this->createStub(AuthorizationCheckerInterface::class);
        $authAllow->method('isGranted')->willReturn(true);
        $evaluator = new MenuExpressionEvaluator($authAllow);

        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker($authAllow, '', null, $evaluator),
        );
        $storage->save(new MenuDefinition(
            code: 'sec_menu',
            name: 'Sec',
            items: [
                new MenuItemNode(
                    id: 'e1',
                    type: 'custom',
                    label: 'Secret',
                    url: '/s',
                    visibilityExpression: "is_granted('ROLE_VIP')",
                ),
            ],
        ));

        // KnpMenuFactoryBridge must not leak visibilityExpression in public extras
        $bridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $bridge->createMenu('sec_menu');
        $child = $knpRoot->getChild('e1');
        self::assertNotNull($child);
        self::assertNull($child->getExtra('visibilityExpression'));

        // LiveUXKnpMenuProvider rejects invalid explicit locale option instead of silently ignoring it
        $provider = new LiveUXKnpMenuProvider($bridge, $manager);
        self::assertTrue($provider->has('liveux:sec_menu'));
        self::assertFalse($provider->has('liveux:sec_menu', ['locale' => '../bad']));

        $this->expectException(\InvalidArgumentException::class);
        $provider->get('liveux:sec_menu', ['locale' => '../bad']);
    }

    public function testRound10ExpressionRangeOomBlockedAndFormTypeValidatesExpressions(): void
    {
        $evaluator = new MenuExpressionEvaluator();
        if ($evaluator->isAvailable()) {
            foreach ([
                '1..99999999',
                '1..10',
                '2 ** 32',
                '-1 == -1',
            ] as $blockedExpr) {
                self::assertFalse($evaluator->evaluate($blockedExpr), sprintf('Expression "%s" must evaluate false', $blockedExpr));
                try {
                    $evaluator->validateExpression($blockedExpr);
                    self::fail(sprintf('Expression "%s" must be rejected by AST allowlist', $blockedExpr));
                } catch (InvalidMenuTreeException) {
                    // Expected
                }
            }

            // Allowed boolean operators and negation work
            $evaluator->validateExpression("not is_guest() and locale in ['tr', 'en']");
            $evaluator->reset();

            // MenuBuilderType enforces expression sandbox on form submission
            $checker = new MenuSecurityChecker(null, '', null, $evaluator);
            $factory = Forms::createFormFactoryBuilder()
                ->addType(new MenuBuilderType(new TreeSerializer(), new TreeValidator(), 'modern', 4, $checker))
                ->getFormFactory();
            $form = $factory->create(MenuBuilderType::class, null, ['return_type' => 'array']);
            $form->submit(json_encode([
                [
                    'id' => 'e1',
                    'type' => 'custom',
                    'label' => 'Evil',
                    'url' => '/evil',
                    'visibilityExpression' => '1..99999999',
                ],
            ], \JSON_THROW_ON_ERROR));
            self::assertFalse($form->isValid());
        }
    }

    public function testRound10UnpublishedLocaleDraftFallbackAndDraftOptimisticLocking(): void
    {
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        // Publish global fallback menu with 2 live items
        $manager->saveRawTree('main', [
            ['id' => 'g1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
            ['id' => 'g2', 'type' => 'custom', 'label' => 'About', 'url' => '/about'],
        ]);
        $etagBeforeDraft = $manager->getMenuEtag('main', 'tr');

        // Saving an unpublished draft for new locale 'tr' MUST NOT wipe live global fallback
        $draftTr = $manager->saveRawTree(
            code: 'main',
            rawItems: [['id' => 't1', 'type' => 'custom', 'label' => 'Anasayfa', 'url' => '/tr']],
            locale: 'tr',
            asDraft: true,
        );
        self::assertTrue($manager->hasMenu('main', 'tr'));
        $liveForTr = $manager->getRenderableItems('main', 'tr');
        self::assertCount(2, $liveForTr);
        self::assertSame('Home', $liveForTr[0]->label);
        self::assertSame($etagBeforeDraft, $manager->getMenuEtag('main', 'tr'));

        // Concurrent draft edit changes getVersionHash() and triggers optimistic-lock 409 conflict
        $vDraft1 = $draftTr->getVersionHash();
        $draftTr2 = $manager->saveRawTree(
            code: 'main',
            rawItems: [['id' => 't1', 'type' => 'custom', 'label' => 'Anasayfa v2', 'url' => '/tr']],
            locale: 'tr',
            expectedVersion: $vDraft1,
            asDraft: true,
        );
        self::assertNotSame($vDraft1, $draftTr2->getVersionHash());

        try {
            $manager->saveRawTree(
                code: 'main',
                rawItems: [['id' => 't1', 'type' => 'custom', 'label' => 'Stale Edit', 'url' => '/tr']],
                locale: 'tr',
                expectedVersion: $vDraft1,
                asDraft: true,
            );
            self::fail('Expected MenuVersionConflictException on stale draft save.');
        } catch (MenuVersionConflictException) {
            // Expected
        }

        // Discarding a never-published locale draft deletes the placeholder row cleanly
        $discarded = $manager->discardDraft('main', 'tr');
        self::assertNull($discarded);
        self::assertNull($storage->find('main', 'tr'));
        self::assertCount(2, $manager->getRenderableItems('main', 'tr'));

        // Publishing a draft clears neverPublished and serves localized items live
        $manager->saveRawTree('main', [['id' => 't1', 'type' => 'custom', 'label' => 'Anasayfa', 'url' => '/tr']], locale: 'tr', asDraft: true);
        $manager->saveRawTree('main', [['id' => 't1', 'type' => 'custom', 'label' => 'Anasayfa Canlı', 'url' => '/tr']], locale: 'tr', asDraft: false);
        $publishedTr = $manager->getRenderableItems('main', 'tr');
        self::assertCount(1, $publishedTr);
        self::assertSame('Anasayfa Canlı', $publishedTr[0]->label);
    }

    public function testRound10DbalUpsertBatchLocalesAndJsonStorageResilience(): void
    {
        $serializer = new TreeSerializer();
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, $serializer);

        // Save new menu with overly long name (clamped to 180 chars) + update + identical update inside active transaction
        $longName = str_repeat('Ü', 220);
        $dbal->save(new MenuDefinition(
            code: 'main',
            name: $longName,
            items: [new MenuItemNode(id: 'i1', type: 'custom', label: 'Home', url: '/')],
            locale: 'tr',
        ));
        $loaded = $dbal->find('main', 'tr');
        self::assertNotNull($loaded);
        self::assertSame(180, mb_strlen($loaded->name, 'UTF-8'));

        $conn->beginTransaction();
        try {
            $dbal->save(new MenuDefinition(
                code: 'main',
                name: 'English Nav',
                items: [new MenuItemNode(id: 'i2', type: 'custom', label: 'EN', url: '/en')],
                locale: 'en',
            ));
            $dbal->save(new MenuDefinition(
                code: 'main',
                name: 'English Nav Updated',
                items: [new MenuItemNode(id: 'i2', type: 'custom', label: 'EN 2', url: '/en')],
                locale: 'en',
            ));
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $batch = $dbal->findByCodeAndLocales('main', ['tr', 'en', 'de']);
        self::assertCount(2, $batch);
        self::assertArrayHasKey('tr', $batch);
        self::assertArrayHasKey('en', $batch);

        // Corrupt items_json row must not crash findAll()
        $conn->insert($dbal->tableName(), [
            'code' => 'corrupt',
            'locale' => '',
            'name' => 'Corrupt',
            'max_depth' => 4,
            'items_json' => '["not-an-object"]',
            'metadata_json' => '{}',
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ]);
        $allDbal = $dbal->findAll();
        self::assertCount(3, $allDbal);

        // JsonFileMenuStorage: DirectoryIterator resilience against corrupt JSON & invalid trees
        $tmpDir = sys_get_temp_dir() . '/lmb_r10_json_' . bin2hex(random_bytes(4));
        $jsonStorage = new JsonFileMenuStorage($tmpDir, $serializer);
        try {
            $jsonStorage->save(new MenuDefinition(
                code: 'footer',
                name: 'Footer',
                items: [new MenuItemNode(id: 'f1', type: 'custom', label: 'Privacy', url: '/privacy')],
            ));
            file_put_contents($tmpDir . '/broken.json', '{invalid-json');
            file_put_contents($tmpDir . '/corrupt_items.json', json_encode([
                'code' => 'corrupt_items',
                'name' => 'Corrupt Items',
                'items' => ['not-an-object'],
            ], \JSON_THROW_ON_ERROR));

            $allJson = $jsonStorage->findAll();
            self::assertCount(2, $allJson);
            $loadedFooter = $jsonStorage->find('footer');
            self::assertNotNull($loadedFooter);
            self::assertCount(1, $loadedFooter->items);
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function testRound10SameDayScheduleSyncBadgeClearAndDynamicNodeBudget(): void
    {
        // Same-day visibleFrom datetime + date-only visibleUntil passes validation and stays visible through 23:59:59.999999
        $validator = new TreeValidator();
        $sameDay = new MenuItemNode(
            id: 'sd1',
            type: 'custom',
            label: 'Flash Sale',
            url: '/sale',
            visibleFrom: '2026-06-15T09:00',
            visibleUntil: '2026-06-15',
        );
        $validator->validate([$sameDay]);

        $checker = new MenuSecurityChecker(null, '');
        self::assertTrue($checker->canViewNode($sameDay, new \DateTimeImmutable('2026-06-15 23:59:59.500000')));
        self::assertFalse($checker->canViewNode($sameDay, new \DateTimeImmutable('2026-06-16 00:00:00.000000')));

        // syncBadge clears obsolete saved badge when live entity returns badge: null, AND dynamic node budget caps at 500
        $source = new class implements DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'cat';
            }

            public function getLabel(): string
            {
                return 'Categories';
            }

            public function getBadgeColor(): string
            {
                return '#4f46e5';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId === '10') {
                    return new MenuSourceItem('10', 'Promo Cat', '/cat/10', badge: null);
                }

                return null;
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                $children = [];
                for ($i = 1; $i <= 650; ++$i) {
                    $children[] = new MenuItemNode(id: 'dyn_' . $i, type: 'custom', label: 'D' . $i, url: '/d/' . $i);
                }

                return $children;
            }
        };

        $registry = new MenuSourceRegistry([$source]);
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: $validator,
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: $checker,
            sourceRegistry: $registry,
        );

        $manager->saveRawTree('dyn_test', [
            ['id' => 'b1', 'type' => 'cat', 'entityId' => '10', 'label' => 'Promo Cat', 'url' => '/old', 'badge' => '50% OFF', 'syncBadge' => true],
            ['id' => 'd_root', 'type' => 'cat', 'label' => 'All Cats', 'url' => '/cats', 'dynamic' => true],
        ]);

        $rendered = $manager->getRenderableItems('dyn_test');
        self::assertCount(2, $rendered);
        self::assertNull($rendered[0]->badge, 'syncBadge must clear obsolete badge when live source returns null');
        self::assertCount(500, $rendered[1]->children, 'Dynamic node expansion must be bounded to MAX_DYNAMIC_NODES (500)');
    }

    public function testRound10TwigNullRequestIsolationSubdirectoryActiveKnpLocaleAndControlCharHref(): void
    {
        $isAdmin = true;
        $authStub = $this->createStub(AuthorizationCheckerInterface::class);
        $authStub->method('isGranted')->willReturnCallback(static function (mixed $attr) use (&$isAdmin): bool {
            return $attr === 'ROLE_ADMIN' ? $isAdmin : true;
        });

        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker($authStub, ''),
        );
        $manager->saveRawTree('nav', [
            ['id' => 'pub', 'type' => 'custom', 'label' => 'Public', 'url' => '/symfony/app/public/products'],
            ['id' => 'adm', 'type' => 'custom', 'label' => 'Admin', 'url' => '/admin', 'roles' => ['ROLE_ADMIN']],
        ]);
        $manager->saveRawTree('nav', [
            ['id' => 'tr1', 'type' => 'custom', 'label' => 'TR Item', 'url' => '/tr'],
        ], locale: 'tr');

        // When Request is null (CLI/Messenger), Twig extension MUST NOT leak admin items to subsequent non-admin render
        $emptyStack = new RequestStack();
        $ext = new MenuBuilderExtension($manager, $emptyStack);
        self::assertCount(2, $ext->getMenuItems('nav'));
        $isAdmin = false;
        self::assertCount(1, $ext->getMenuItems('nav'));

        // Non-standard request locale (en_US.UTF-8) must NOT crash Twig extension or KnpMenuFactoryBridge
        $posixStack = new RequestStack();
        $posixReq = Request::create('https://example.com/symfony/app/public/products', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/symfony/app/public/index.php',
            'SCRIPT_FILENAME' => '/var/www/symfony/app/public/index.php',
            'REQUEST_URI' => '/symfony/app/public/products',
        ]);
        $posixReq->setLocale('en_US.UTF-8');
        $posixStack->push($posixReq);

        $extPosix = new MenuBuilderExtension($manager, $posixStack);
        $itemsPosix = $extPosix->getMenuItems('nav');
        self::assertCount(1, $itemsPosix);
        self::assertNotSame('', $extPosix->getMenuEtag('nav'));

        // Subdirectory base URL (/symfony/app/public) matches active node
        self::assertTrue($extPosix->isNodeActive($itemsPosix[0], false));

        // In-request mutation immediately invalidates Twig per-request memoization
        $manager->saveRawTree('nav', [
            ['id' => 'new1', 'type' => 'custom', 'label' => 'Updated', 'url' => '/updated'],
        ]);
        $afterMutation = $extPosix->getMenuItems('nav');
        self::assertSame('Updated', $afterMutation[0]->label);

        // LiveUXKnpMenuProvider explicit ['locale' => ''] loads global menu even when request locale is 'tr'
        $trStack = new RequestStack();
        $trReq = Request::create('https://example.com/tr');
        $trReq->setLocale('tr');
        $trStack->push($trReq);
        $bridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager, $trStack);
        $provider = new LiveUXKnpMenuProvider($bridge, $manager, $trStack);

        $globalKnp = $provider->get('liveux:nav', ['locale' => '']);
        self::assertNotNull($globalKnp->getChild('new1'));
        self::assertNull($globalKnp->getChild('tr1'));

        // _link.html.twig blocks embedded control chars (/\t/evil.com) -> href="#"
        $loader = new FilesystemLoader([__DIR__ . '/../../../templates']);
        $loader->addPath(__DIR__ . '/../../../templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension($extPosix);
        $renderedLink = $twig->createTemplate("{% import '@LiveUXMenuBuilder/render/_link.html.twig' as lmb %}{{ lmb.link(item, 'nav-link') }}")->render([
            'item' => new MenuItemNode(id: 'x1', type: 'custom', label: 'TabRedirect', url: "/\t/evil.com"),
        ]);
        self::assertStringContainsString('href="#"', $renderedLink);
    }

    public function testRound10IconBoundsDigitIdNestedLocalPathDiscardIconsAndListenerResilience(): void
    {
        $tmpIconDir = sys_get_temp_dir() . '/lmb_r10_icons_' . bin2hex(random_bytes(4));
        @mkdir($tmpIconDir . '/app/nav', 0755, true);
        file_put_contents($tmpIconDir . '/app/nav/home.svg', '<svg viewBox="0 0 24 24"><path d="M1 1h2"/></svg>');

        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturn('<svg><path d="M0 0"/></svg>');

        $deepBody = str_repeat('<g>', 35) . '<path d="M1 1"/>' . str_repeat('</g>', 35);
        $digitIdBody = '<defs><clipPath id="0clip"><rect width="12" height="12"/></clipPath></defs><path clip-path="url(#0clip)" d="M0 0h10"/>';

        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($deepBody, $digitIdBody): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode(['icons' => ['lucide:deep', 'lucide:digit'], 'total' => 2], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode([
                'width' => 24,
                'height' => 24,
                'icons' => [
                    'deep' => ['body' => $deepBody],
                    'digit' => ['body' => $digitIdBody],
                ],
            ], \JSON_THROW_ON_ERROR));
        });

        try {
            $provider = new UxIconProvider($renderer, $tmpIconDir, $httpClient, new ArrayAdapter(), true, ['lucide'], true);

            // Local nested path (app:nav:home) renders cleanly when SVG exists on disk
            self::assertTrue($provider->isIconLocked('app:nav:home'));
            self::assertStringContainsString('<svg', $provider->render('app:nav:home'));

            // Digit-prefixed SVG id="0clip" and url(#0clip) are both prefixed cleanly
            $search = $provider->searchRemote('di', 'lucide', 10);
            $byName = [];
            foreach ($search['items'] as $entry) {
                $byName[$entry['name']] = $entry['svg'];
            }
            self::assertArrayHasKey('lucide:digit', $byName);
            self::assertStringContainsString('id="lmb_', $byName['lucide:digit']);
            self::assertStringContainsString('clip-path="url(#lmb_', $byName['lucide:digit']);

            // Deep nesting (>24) is bounded (inner <path> at depth 35 dropped)
            self::assertArrayHasKey('lucide:deep', $byName);
            self::assertStringNotContainsString('<path', $byName['lucide:deep']);

            // API discardDraft returns iconSvgs & lockedIcons, and MenuBuilderComponent separates hasEditPermission vs disabled
            $checker = new MenuSecurityChecker(null, '');
            $manager = new MenuManager(new InMemoryMenuStorage(), new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), $checker);
            $manager->saveRawTree('ico_menu', [['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/', 'icon' => 'app:nav:home']]);
            $manager->saveRawTree('ico_menu', [['id' => 'i2', 'type' => 'custom', 'label' => 'Draft', 'url' => '/d']], asDraft: true);

            $controller = new MenuBuilderApiController($manager, new MenuSourceRegistry(), $checker, null, 4, $provider);
            $req = Request::create('/save', 'POST', content: '{"code":"ico_menu","discardDraft":true}');
            $req->headers->set('Content-Type', 'application/json');
            $res = $controller->save($req);
            $data = json_decode((string) $res->getContent(), true, 16, \JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertArrayHasKey('iconSvgs', $data);
            self::assertArrayHasKey('lockedIcons', $data);
            self::assertIsArray($data['lockedIcons']);
            self::assertContains('app:nav:home', $data['lockedIcons']);

            $component = new MenuBuilderComponent(
                $manager,
                new MenuSourceRegistry(),
                new TreeSerializer(),
                $this->createStub(UrlGeneratorInterface::class),
                securityChecker: $checker,
            );
            $component->disabled = true;
            self::assertTrue($component->hasEditPermission());
            self::assertFalse($component->canEdit());

            // Doctrine listener swallows misconfigured invalid menu code instead of aborting business entity flush
            $listener = new MenuCacheDoctrineListener($manager);
            $listener->handleEntity(new DummyInvalidCodeChildEntity());
            self::assertNotNull($manager->getMenu('ico_menu'));
        } finally {
            @unlink($tmpIconDir . '/app/nav/home.svg');
            @rmdir($tmpIconDir . '/app/nav');
            @rmdir($tmpIconDir . '/app');
            @rmdir($tmpIconDir);
        }
    }

    public function testRound11ListMenusDraftCountDynamicSourceExceptionGuardAndLeadingBackslashUrl(): void
    {
        // Single leading backslash URL is rejected consistently with _link.html.twig
        self::assertFalse(TreeValidator::isSafeUrl('\\admin'));

        // Failing DynamicMenuSourceInterface must not crash storefront getRenderableItems()
        $throwingSource = new class implements DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'boom';
            }

            public function getLabel(): string
            {
                return 'Boom';
            }

            public function getBadgeColor(): string
            {
                return '#ef4444';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                return null;
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                throw new \RuntimeException('Transient DB outage');
            }
        };

        $registry = new MenuSourceRegistry([$throwingSource]);
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        // Draft-only menu reports actual draft itemCount in listMenus() (not 0)
        $manager->saveRawTree('draft_only', [
            ['id' => 'd1', 'type' => 'custom', 'label' => 'A', 'url' => '/a'],
            ['id' => 'd2', 'type' => 'custom', 'label' => 'B', 'url' => '/b'],
        ], asDraft: true);
        $listed = $manager->listMenus();
        self::assertCount(1, $listed);
        self::assertSame(2, $listed[0]['itemCount']);
        self::assertTrue($listed[0]['hasDraft']);

        // Storefront survives throwing dynamic source and preserves manual sibling/root items
        $manager->saveRawTree('live_boom', [
            ['id' => 'b1', 'type' => 'boom', 'label' => 'Live Cats', 'url' => '/cats', 'dynamic' => true],
        ]);
        $rendered = $manager->getRenderableItems('live_boom');
        self::assertCount(1, $rendered);
        self::assertSame([], $rendered[0]->children);
    }

    public function testRound13CloneAndSaveReturnLiveHealthAndIconBootstrap(): void
    {
        $source = new class implements MenuSourceInterface {
            public function getKey(): string
            {
                return 'cat';
            }

            public function getLabel(): string
            {
                return 'Categories';
            }

            public function getBadgeColor(): string
            {
                return '#4f46e5';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId === 'renamed') {
                    return new MenuSourceItem(
                        entityId: 'renamed',
                        label: 'Fresh Title',
                        url: '/categories/fresh',
                    );
                }

                return null;
            }
        };

        $iconProvider = $this->createStub(IconProviderInterface::class);
        $iconProvider->method('isAvailable')->willReturn(true);
        $iconProvider->method('warmAndRender')->willReturnCallback(
            static fn (string $name): string => '<svg data-icon="' . htmlspecialchars($name, \ENT_QUOTES) . '"><path d="M0 0"/></svg>',
        );
        $iconProvider->method('isIconLocked')->willReturnCallback(
            static fn (string $name): bool => $name === 'lucide:home',
        );

        $checker = new MenuSecurityChecker(null, '');
        $registry = new MenuSourceRegistry([$source]);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: $checker,
            sourceRegistry: $registry,
        );
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: $registry,
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: $iconProvider,
        );

        $manager->saveRawTree('src_menu', [
            [
                'id' => 'orig_broken',
                'type' => 'cat',
                'entityId' => 'missing',
                'label' => 'Missing Category',
                'url' => '/categories/missing',
                'icon' => 'lucide:home',
            ],
            [
                'id' => 'orig_stale',
                'type' => 'cat',
                'entityId' => 'renamed',
                'label' => 'Old Title',
                'url' => '/categories/old',
                'syncLabel' => false,
            ],
        ]);

        $clonedNodes = $manager->getClonedNodes('src_menu');
        self::assertCount(2, $clonedNodes);
        self::assertNotSame('orig_broken', $clonedNodes[0]->id);
        self::assertNotSame('orig_stale', $clonedNodes[1]->id);

        $cloneReq = Request::create('/clone', 'POST', content: json_encode(['fromCode' => 'src_menu'], \JSON_THROW_ON_ERROR));
        $cloneReq->headers->set('Content-Type', 'application/json');
        $cloneRes = $controller->cloneMenu($cloneReq);
        self::assertSame(Response::HTTP_OK, $cloneRes->getStatusCode());

        $cloneData = json_decode((string) $cloneRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($cloneData);
        $clonedItems = $cloneData['items'] ?? null;
        $brokenIds = $cloneData['brokenIds'] ?? null;
        $staleLabels = $cloneData['staleLabels'] ?? null;
        $iconSvgs = $cloneData['iconSvgs'] ?? null;
        self::assertIsArray($clonedItems);
        self::assertIsArray($brokenIds);
        self::assertIsArray($staleLabels);
        self::assertIsArray($iconSvgs);
        self::assertCount(2, $clonedItems);
        self::assertCount(1, $brokenIds);
        self::assertIsArray($clonedItems[0]);
        self::assertIsArray($clonedItems[1]);
        $brokenItemId = $clonedItems[0]['id'] ?? null;
        $staleItemId = $clonedItems[1]['id'] ?? null;
        self::assertIsString($brokenItemId);
        self::assertIsString($staleItemId);
        self::assertSame($brokenItemId, $brokenIds[0]);
        self::assertArrayHasKey($staleItemId, $staleLabels);
        self::assertIsArray($staleLabels[$staleItemId]);
        self::assertSame('Fresh Title', $staleLabels[$staleItemId]['fresh'] ?? null);
        self::assertArrayHasKey('lucide:home', $iconSvgs);
        self::assertSame(['lucide:home'], $cloneData['lockedIcons']);

        $saveReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'target_menu',
            'items' => [
                [
                    'id' => 't_broken',
                    'type' => 'cat',
                    'entityId' => 'missing',
                    'label' => 'Deleted',
                    'url' => '/missing',
                ],
                [
                    'id' => 't_stale',
                    'type' => 'cat',
                    'entityId' => 'renamed',
                    'label' => 'Old Title',
                    'url' => '/old',
                    'syncLabel' => false,
                ],
            ],
        ], \JSON_THROW_ON_ERROR));
        $saveReq->headers->set('Content-Type', 'application/json');
        $saveRes = $controller->save($saveReq);
        self::assertSame(Response::HTTP_OK, $saveRes->getStatusCode());

        $saveData = json_decode((string) $saveRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($saveData);
        self::assertSame(['t_broken'], $saveData['brokenIds']);
        self::assertSame([
            't_stale' => ['current' => 'Old Title', 'fresh' => 'Fresh Title'],
        ], $saveData['staleLabels']);
    }

    public function testRound14MultiMenuCreateUpdateDeleteAndApiManagementGuard(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 5,
            iconProvider: null,
            allowMenuManagement: true,
        );

        // 1. Create starter menu with 2 levels + draft on main
        $manager->saveRawTree('main', [
            [
                'id' => 'm1',
                'type' => 'custom',
                'label' => 'Parent',
                'url' => '/parent',
                'children' => [
                    ['id' => 'm2', 'type' => 'custom', 'label' => 'Child', 'url' => '/child'],
                ],
            ],
        ], name: 'Ana Menü', maxDepth: 4, locale: 'tr');

        // 2. createMenu creates cloned menu via API (201 Created) & rejects duplicate (409) & >64 char code (422)
        $createReq = Request::create('/menu/create', 'POST', content: json_encode([
            'code' => 'kurumsal_footer',
            'name' => 'Kurumsal Footer',
            'maxDepth' => 3,
            'locale' => 'tr',
            'fromCode' => 'main',
            'fromLocale' => 'tr',
            'locales' => ['tr', 'en'],
        ], \JSON_THROW_ON_ERROR));
        $createReq->headers->set('Content-Type', 'application/json');
        $createRes = $controller->createMenu($createReq);
        self::assertSame(Response::HTTP_CREATED, $createRes->getStatusCode());

        $createData = json_decode((string) $createRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($createData);
        self::assertSame('kurumsal_footer', $createData['code']);
        self::assertSame('Kurumsal Footer', $createData['name']);
        self::assertSame(3, $createData['maxDepth']);
        self::assertIsArray($createData['items']);
        self::assertCount(1, $createData['items']);
        self::assertIsArray($createData['locales']);
        self::assertCount(2, $createData['locales']);
        self::assertIsArray($createData['availableMenus']);
        self::assertCount(2, $createData['availableMenus']);

        // Duplicate code returns 409 menu_exists
        $dupRes = $controller->createMenu($createReq);
        self::assertSame(Response::HTTP_CONFLICT, $dupRes->getStatusCode());
        $dupData = json_decode((string) $dupRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($dupData);
        self::assertSame('menu_exists', $dupData['code']);

        // >64-char code fails directly in MenuManager::createMenu()
        try {
            $manager->createMenu(str_repeat('a', 65), 'Too Long');
            self::fail('Expected InvalidMenuTreeException for >64 char code.');
        } catch (InvalidMenuTreeException) {
            // Expected
        }

        try {
            $manager->createMenu('kurumsal_footer', 'Dup');
            self::fail('Expected MenuAlreadyExistsException for existing code.');
        } catch (MenuAlreadyExistsException) {
            // Expected
        }

        // 3. updateMenu renames menu while preserving items, enforces depth & version conflict
        $version = is_string($createData['version'] ?? null) ? $createData['version'] : '';
        $tooShallowReq = Request::create('/menu/update', 'POST', content: json_encode([
            'code' => 'kurumsal_footer',
            'locale' => 'tr',
            'name' => 'Renamed Footer',
            'maxDepth' => 1,
            'expectedVersion' => $version,
        ], \JSON_THROW_ON_ERROR));
        $tooShallowReq->headers->set('Content-Type', 'application/json');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $controller->updateMenu($tooShallowReq)->getStatusCode());

        // Also catches draft exceeding maxDepth when live tree is shallower
        $manager->saveRawTree('kurumsal_footer', [
            [
                'id' => 'd1',
                'type' => 'custom',
                'label' => 'Draft L1',
                'url' => '/d1',
                'children' => [
                    [
                        'id' => 'd2',
                        'type' => 'custom',
                        'label' => 'Draft L2',
                        'url' => '/d2',
                        'children' => [
                            ['id' => 'd3', 'type' => 'custom', 'label' => 'Draft L3', 'url' => '/d3'],
                        ],
                    ],
                ],
            ],
        ], locale: 'tr', asDraft: true);

        try {
            $manager->updateMenuSettings('kurumsal_footer', 'Draft Conflict', maxDepth: 2, locale: 'tr');
            self::fail('Expected InvalidMenuTreeException when server draft exceeds new maxDepth.');
        } catch (InvalidMenuTreeException) {
            // Expected
        }

        $updateReq = Request::create('/menu/update', 'POST', content: json_encode([
            'code' => 'kurumsal_footer',
            'locale' => 'tr',
            'name' => 'Güncel Footer',
            'maxDepth' => 4,
            'forceOverwrite' => true,
        ], \JSON_THROW_ON_ERROR));
        $updateReq->headers->set('Content-Type', 'application/json');
        $updateRes = $controller->updateMenu($updateReq);
        self::assertSame(Response::HTTP_OK, $updateRes->getStatusCode());
        $updateData = json_decode((string) $updateRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($updateData);
        self::assertSame('Güncel Footer', $updateData['name']);
        self::assertSame(4, $updateData['maxDepth']);
        self::assertTrue($updateData['hasDraft']);

        // 4. loadMenu with ?locales=tr,en populates locale summaries + availableMenus
        $loadRes = $controller->loadMenu('kurumsal_footer', Request::create('/menu/kurumsal_footer?locale=tr&locales=tr,en'));
        self::assertSame(Response::HTTP_OK, $loadRes->getStatusCode());
        $loadData = json_decode((string) $loadRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($loadData);
        self::assertSame('Güncel Footer', $loadData['name']);
        self::assertIsArray($loadData['locales']);
        self::assertCount(2, $loadData['locales']);

        // 5. deleteMenu removes all locale variants
        $manager->saveRawTree('kurumsal_footer', [['id' => 'e1', 'type' => 'custom', 'label' => 'EN', 'url' => '/en']], locale: 'en');
        $deleteReq = Request::create('/menu/delete', 'POST', content: json_encode(['code' => 'kurumsal_footer'], \JSON_THROW_ON_ERROR));
        $deleteReq->headers->set('Content-Type', 'application/json');
        $deleteRes = $controller->deleteMenu($deleteReq);
        self::assertSame(Response::HTTP_OK, $deleteRes->getStatusCode());
        $deleteData = json_decode((string) $deleteRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($deleteData);
        self::assertSame(2, $deleteData['deletedCount']);
        self::assertNull($manager->getMenu('kurumsal_footer', 'tr'));
        self::assertNull($manager->getMenu('kurumsal_footer', 'en'));

        // 6. Disabled allowMenuManagement blocks create/update/delete endpoints with 403
        $lockedController = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: null,
            allowMenuManagement: false,
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $lockedController->createMenu($createReq)->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $lockedController->updateMenu($updateReq)->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $lockedController->deleteMenu($deleteReq)->getStatusCode());
    }

    public function testRound15StorageFastPathsAndSymlinkImportGuard(): void
    {
        $serializer = new TreeSerializer();
        $checker = new MenuSecurityChecker(null, '');

        // 1. DoctrineDbalMenuStorage fast paths (hasCode, listSummaries without full node hydration, deleteByCode)
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbStorage = new DoctrineDbalMenuStorage($connection, $serializer);
        $dbManager = new MenuManager(
            storage: $dbStorage,
            validator: new TreeValidator(),
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        self::assertFalse($dbStorage->hasCode('footer_nav'));
        $dbManager->createMenu('footer_nav', 'Footer Navigasyon', maxDepth: 3, locale: 'tr');
        $dbManager->saveRawTree('footer_nav', [
            [
                'id' => 'f1',
                'type' => 'custom',
                'label' => 'Hakkımızda',
                'url' => '/hakkimizda',
                'children' => [
                    ['id' => 'f2', 'type' => 'custom', 'label' => 'Ekip', 'url' => '/ekip'],
                ],
            ],
        ], name: 'Footer Navigasyon', maxDepth: 3, locale: 'tr');
        $dbManager->saveRawTree('footer_nav', [
            ['id' => 'fe1', 'type' => 'custom', 'label' => 'About', 'url' => '/about'],
        ], name: 'Footer EN', maxDepth: 3, locale: 'en', asDraft: true);

        self::assertTrue($dbStorage->hasCode('footer_nav'));
        $summaries = $dbManager->listMenus();
        self::assertCount(2, $summaries);
        self::assertSame('en', $summaries[0]['locale']);
        self::assertSame(1, $summaries[0]['itemCount']);
        self::assertTrue($summaries[0]['hasDraft']);
        self::assertSame('tr', $summaries[1]['locale']);
        self::assertSame(2, $summaries[1]['itemCount']);
        self::assertFalse($summaries[1]['hasDraft']);

        self::assertSame(2, $dbManager->deleteMenuAllLocales('footer_nav'));
        self::assertFalse($dbStorage->hasCode('footer_nav'));
        self::assertSame([], $dbManager->listMenus());

        // 2. JsonFileMenuStorage hasCode & deleteByCode
        $tmpJsonDir = sys_get_temp_dir() . '/lmb_r15_json_' . bin2hex(random_bytes(4));
        mkdir($tmpJsonDir, 0775, true);
        try {
            $jsonStorage = new JsonFileMenuStorage($tmpJsonDir, $serializer);
            $jsonStorage->save(new MenuDefinition('promo', 'Promo TR', [], 3, 'tr'));
            $jsonStorage->save(new MenuDefinition('promo', 'Promo EN', [], 3, 'en'));
            $jsonStorage->save(new MenuDefinition('main', 'Main', [], 4, null));

            self::assertTrue($jsonStorage->hasCode('promo'));
            self::assertSame(2, $jsonStorage->deleteByCode('promo'));
            self::assertFalse($jsonStorage->hasCode('promo'));
            self::assertTrue($jsonStorage->hasCode('main'));
        } finally {
            foreach (glob($tmpJsonDir . '/*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpJsonDir);
        }

        // 3. InMemoryMenuStorage hasCode & deleteByCode
        $memStorage = new InMemoryMenuStorage();
        $memStorage->save(new MenuDefinition('sidebar', 'Sidebar', [], 3, 'tr'));
        self::assertTrue($memStorage->hasCode('sidebar'));
        self::assertSame(1, $memStorage->deleteByCode('sidebar'));
        self::assertFalse($memStorage->hasCode('sidebar'));
    }

    public function testRound16ContrastLocaleControlCharsAndJsonSummaries(): void
    {
        $serializer = new TreeSerializer();
        $validator = new TreeValidator();
        $checker = new MenuSecurityChecker(null, '');

        // 1. Storefront WCAG custom badge contrast parity + _link.html.twig rendering
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#facc15'));
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#fff'));
        self::assertSame('#ffffff', MenuBuilderExtension::getContrastTextColor('#4f46e5'));
        self::assertSame('#ffffff', MenuBuilderExtension::getContrastTextColor('#111827'));

        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: $validator,
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        $manager->saveRawTree('main', [
            ['id' => 'g1', 'type' => 'custom', 'label' => 'Global Link', 'url' => '/global', 'badge' => 'New', 'badgeVariant' => 'custom', 'badgeColor' => '#facc15'],
        ], name: 'Global Main', locale: null);
        $manager->saveRawTree('main', [
            ['id' => 't1', 'type' => 'custom', 'label' => 'Türkçe Link', 'url' => '/tr-link', 'badge' => 'Dark', 'badgeVariant' => 'custom', 'badgeColor' => '#111827'],
        ], name: 'TR Main', locale: 'tr');

        $requestStack = new RequestStack();
        $req = Request::create('/tr');
        $req->setLocale('tr');
        $requestStack->push($req);

        $ext = new MenuBuilderExtension($manager, $requestStack);
        self::assertSame('background:#facc15;color:#000000;', $ext->getBadgeStyle(new MenuItemNode(id: 'b1', type: 'custom', label: 'A', badge: 'X', badgeVariant: 'custom', badgeColor: '#facc15')));
        self::assertSame('', $ext->getBadgeStyle(new MenuItemNode(id: 'b2', type: 'custom', label: 'A', badge: 'X', badgeVariant: 'promo', badgeColor: '#facc15')));

        $loader = new FilesystemLoader([__DIR__ . '/../../../templates']);
        $loader->addPath(__DIR__ . '/../../../templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension($ext);

        // Request locale applies by default, while explicit locale: null renders the global menu
        $defaultTrHtml = $ext->renderMenu($twig, 'main');
        self::assertStringContainsString('Türkçe Link', $defaultTrHtml);
        self::assertStringContainsString('background:#111827;color:#ffffff;', $defaultTrHtml);

        $explicitGlobalHtml = $ext->renderMenu($twig, 'main', ['locale' => null]);
        self::assertStringContainsString('Global Link', $explicitGlobalHtml);
        self::assertStringContainsString('background:#facc15;color:#000000;', $explicitGlobalHtml);
        self::assertStringNotContainsString('Türkçe Link', $explicitGlobalHtml);

        // LiveUXKnpMenuProvider honors explicit ['locale' => null] as well
        $manager->saveRawTree('only_tr', [
            ['id' => 'ot1', 'type' => 'custom', 'label' => 'Only TR', 'url' => '/only-tr'],
        ], name: 'Only TR', locale: 'tr');
        $knpProvider = new LiveUXKnpMenuProvider(
            new KnpMenuFactoryBridge(new MenuFactory(), $manager, $requestStack),
            $manager,
            $requestStack,
        );
        self::assertTrue($knpProvider->has('liveux:only_tr'));
        self::assertFalse($knpProvider->has('liveux:only_tr', ['locale' => null]));
        $globalKnpRoot = $knpProvider->get('liveux:main', ['locale' => null]);
        self::assertSame('Global Link', $globalKnpRoot->getChild('g1')?->getLabel());

        // 2. TreeValidator control-char & route hardening + TreeSerializer DoS caps
        self::assertFalse(TreeValidator::isSafeUrl("/promo\r\nSet-Cookie: a=1"));
        self::assertFalse(TreeValidator::isSafeUrl("https://example.com/\x00evil"));
        self::assertTrue(TreeValidator::isSafeUrl('https://example.com/ok'));

        foreach ([
            new MenuItemNode(id: 'c1', type: 'custom', label: "Bad\nLabel", url: '/ok'),
            new MenuItemNode(id: 'c2', type: 'custom', label: 'Ok', url: '/ok', badge: "Bad\rBadge"),
            new MenuItemNode(id: 'c3', type: 'app_route', label: 'Ok', url: '/ok', route: 'bad route name'),
            new MenuItemNode(id: 'c4', type: 'custom', label: 'Ok', url: '/ok', attributes: ['data-test' => "val\x00"]),
        ] as $badNode) {
            $threw = false;
            try {
                $validator->validate([$badNode]);
            } catch (InvalidMenuTreeException) {
                $threw = true;
            }
            self::assertTrue($threw, sprintf('Expected InvalidMenuTreeException for node "%s".', $badNode->id));
        }

        // Serializer bounds >64 entries while keeping 21..64 intact so validator still rejects >20
        $hugeRoles = array_map(static fn (int $i): string => 'ROLE_' . $i, range(1, 200));
        $denormalized = $serializer->denormalizeItems([
            ['id' => 'd1', 'type' => 'custom', 'label' => 'Item', 'url' => '/', 'roles' => $hugeRoles],
        ]);
        self::assertCount(64, $denormalized[0]->roles);
        try {
            $validator->validate($denormalized);
            self::fail('Expected InvalidMenuTreeException for >20 roles.');
        } catch (InvalidMenuTreeException) {
            // Expected
        }

        // 3. JsonFileMenuStorage listSummaries / countAll + MenuManager clone fallback & updateMenuSettings non-shadowing
        $tmpJsonDir = sys_get_temp_dir() . '/lmb_r16_json_' . bin2hex(random_bytes(4));
        mkdir($tmpJsonDir, 0775, true);
        try {
            $jsonStorage = new JsonFileMenuStorage($tmpJsonDir, $serializer);
            $jsonManager = new MenuManager(
                storage: $jsonStorage,
                validator: $validator,
                serializer: $serializer,
                urlResolver: new ChainUrlResolver(),
                securityChecker: $checker,
            );

            $jsonManager->saveRawTree('main', [
                ['id' => 'gm1', 'type' => 'custom', 'label' => 'Global Root', 'url' => '/root'],
            ], name: 'Ana Menü', maxDepth: 4, locale: null);
            $jsonManager->saveRawTree('footer', [
                ['id' => 'fd1', 'type' => 'custom', 'label' => 'Draft Link', 'url' => '/draft'],
            ], name: 'Footer', maxDepth: 3, locale: 'tr', asDraft: true);

            self::assertSame(2, $jsonStorage->countAll());
            $jsonSummaries = $jsonManager->listMenus();
            self::assertCount(2, $jsonSummaries);
            self::assertSame('footer', $jsonSummaries[0]['code']);
            self::assertTrue($jsonSummaries[0]['hasDraft']);
            self::assertSame(1, $jsonSummaries[0]['itemCount']);
            self::assertSame('main', $jsonSummaries[1]['code']);
            self::assertFalse($jsonSummaries[1]['hasDraft']);
            self::assertSame(1, $jsonSummaries[1]['itemCount']);

            // Cloning from global menu when requesting fromLocale='tr' falls back to global seamlessly
            $clonedEn = $jsonManager->createMenu('en_copy', 'EN Copy', maxDepth: 3, locale: 'en', fromCode: 'main', fromLocale: 'tr');
            self::assertCount(1, $clonedEn->items);
            self::assertSame('Global Root', $clonedEn->items[0]->label);

            // updateMenuSettings on an empty uninitialized locale keeps global fallback active on storefront
            $updatedEnSettings = $jsonManager->updateMenuSettings('main', 'English Main', maxDepth: 4, locale: 'en');
            self::assertTrue(($updatedEnSettings->metadata['neverPublished'] ?? false) === true);
            $frontEn = $jsonManager->getRenderableItems('main', 'en');
            self::assertCount(1, $frontEn);
            self::assertSame('Global Root', $frontEn[0]->label);
        } finally {
            foreach (glob($tmpJsonDir . '/*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpJsonDir);
        }
    }

    public function testRound17FileManagerBridgeAssetUsageAndImageExtraFields(): void
    {
        $processor = new Processor();
        $processedConfig = $processor->processConfiguration(new Configuration(), [[
            'extra_fields' => [
                'heroImage' => ['type' => 'image', 'label' => 'Hero Image'],
                'docLink' => ['type' => 'url', 'label' => 'Docs'],
            ],
            'file_manager' => [
                'enabled' => true,
                'profile' => 'media',
            ],
        ]]);
        self::assertSame('image', $processedConfig['extra_fields']['heroImage']['type']);
        self::assertSame('media', $processedConfig['file_manager']['profile']);

        $validator = new TreeValidator(extraFields: [
            'heroImage' => ['type' => 'image', 'label' => 'Hero'],
            'docLink' => ['type' => 'url', 'label' => 'Docs'],
        ]);
        $validator->validate([
            new MenuItemNode(
                id: 'ok-node',
                type: 'custom',
                label: 'Valid',
                url: '/home',
                extra: [
                    'heroImage' => '/uploads/promo/hero.webp',
                    'docLink' => '#section-1',
                ],
            ),
        ]);

        $imageJsRejected = false;
        try {
            $validator->validate([
                new MenuItemNode(
                    id: 'bad-img',
                    type: 'custom',
                    label: 'Bad',
                    url: '/home',
                    extra: ['heroImage' => 'javascript:alert(1)'],
                ),
            ]);
        } catch (InvalidMenuTreeException) {
            $imageJsRejected = true;
        }
        self::assertTrue($imageJsRejected);

        $imageHashRejected = false;
        try {
            $validator->validate([
                new MenuItemNode(
                    id: 'bad-hash',
                    type: 'custom',
                    label: 'Bad Hash',
                    url: '/home',
                    extra: ['heroImage' => '#only-fragment'],
                ),
            ]);
        } catch (InvalidMenuTreeException) {
            $imageHashRejected = true;
        }
        self::assertTrue($imageHashRejected);

        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: 'header',
            name: 'Ana Menü',
            items: [
                new MenuItemNode(
                    id: 'n-published',
                    type: 'custom',
                    label: 'Kampanyalar',
                    url: '/kampanyalar',
                    extra: [
                        'bannerImage' => '/uploads/promo/hero.jpg?v=2#crop',
                        'heroImage' => '/uploads/promo/card.webp',
                    ],
                ),
            ],
            metadata: [
                'draft' => [
                    'items' => [
                        [
                            'id' => 'n-draft',
                            'label' => 'Taslak Öğe',
                            'url' => '/taslak',
                            'extra' => [
                                'bannerImage' => '/uploads/promo/draft-only.png',
                            ],
                        ],
                    ],
                ],
            ],
        ));

        $usageChecker = new MenuBuilderAssetUsageChecker($storage, [
            'heroImage' => ['type' => 'image'],
        ]);
        $profileDefault = $this->makeFileManagerProfile('default', true);
        $volume = new VolumeConfig(
            name: 'uploads',
            label: 'Uploads',
            group: 'local',
            driver: 'LocalFileSystem',
            path: '/tmp/uploads',
            urlPrefix: '/uploads',
        );

        $heroRefs = $usageChecker->findUsages($profileDefault, $volume, 'promo/hero.jpg', false);
        self::assertCount(1, $heroRefs);
        self::assertSame('header (published) > Kampanyalar', $heroRefs[0]->label);

        $draftRefs = $usageChecker->findUsages($profileDefault, $volume, 'promo/draft-only.png', false);
        self::assertCount(1, $draftRefs);
        self::assertSame('header (draft) > Taslak Öğe', $draftRefs[0]->label);

        $folderRefs = $usageChecker->findUsages($profileDefault, $volume, 'promo', true);
        self::assertCount(2, $folderRefs);

        self::assertSame([], $usageChecker->findUsages($profileDefault, $volume, 'promo/unused.jpg', false));

        $deniedProfile = $this->makeFileManagerProfile('restricted', false);
        $allowedProfile = $this->makeFileManagerProfile('media', true);

        $configProvider = $this->makeFileManagerConfigProvider([
            'restricted' => $deniedProfile,
            'media' => $allowedProfile,
        ], $volume);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')
            ->willReturnCallback(static fn (string $name): string => match ($name) {
                'liveux_file_manager_dialog' => '/admin/file-manager/dialog',
                default => '/api/menus',
            });

        $authorizer = new FileManagerAuthorizer();
        $bridge = new FileManagerBridge($urlGenerator, 'restricted', $configProvider, $authorizer);

        self::assertSame('media', $bridge->resolveAuthorizedProfile());
        self::assertTrue($bridge->isAvailable());
        self::assertNull($bridge->resolveAuthorizedProfile('restricted'));
        self::assertTrue($bridge->isConfigured('restricted'));
        self::assertSame('/admin/file-manager/dialog', $bridge->getDialogUrl());

        $deniedOnlyProvider = $this->makeFileManagerConfigProvider([
            'restricted' => $deniedProfile,
        ], $volume);

        $deniedBridge = new FileManagerBridge($urlGenerator, 'restricted', $deniedOnlyProvider, $authorizer);
        self::assertNull($deniedBridge->resolveAuthorizedProfile('restricted'));
        self::assertFalse($deniedBridge->isAvailable('restricted'));
        self::assertTrue($deniedBridge->isConfigured());

        $serializer = new TreeSerializer();
        $treeManager = new MenuManager(
            $storage,
            new TreeValidator(),
            $serializer,
            new ChainUrlResolver([]),
            new MenuSecurityChecker(),
        );
        $component = new MenuBuilderComponent(
            menuManager: $treeManager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: $serializer,
            urlGenerator: $urlGenerator,
            fileManagerBridge: $bridge,
        );
        self::assertTrue($component->isFileManagerEnabled());
        self::assertSame('media', $component->getEffectiveFileManagerProfile());
        self::assertSame('/admin/file-manager/dialog', $component->getFileManagerDialogUrl());

        $component->disabled = true;
        self::assertFalse($component->isFileManagerEnabled());
        self::assertSame('', $component->getEffectiveFileManagerProfile());
        self::assertSame('', $component->getFileManagerDialogUrl());

        $noBridgeComponent = new MenuBuilderComponent(
            menuManager: $treeManager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: $serializer,
            urlGenerator: $urlGenerator,
        );
        self::assertFalse($noBridgeComponent->isFileManagerEnabled());
        self::assertSame('', $noBridgeComponent->getFileManagerDialogUrl());
    }

    public function testRound18HardeningUsageCheckerOptimisticDiscardAndAtomicCreate(): void
    {
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: 'promo_menu',
            name: 'Promo',
            items: [
                new MenuItemNode(
                    id: 'enc-node',
                    type: 'custom',
                    label: 'Yaz Kampanyası',
                    url: '/kampanya',
                    extra: [
                        'bannerImage' => '/uploads/promo/yaz%20kampanyas%C4%B1.jpg',
                        'bannerUrl' => '/promo',
                    ],
                ),
            ],
        ));

        $checker = new MenuBuilderAssetUsageChecker($storage);
        $profile = $this->makeFileManagerProfile('default', true);
        $volume = new VolumeConfig(
            name: 'uploads',
            label: 'Uploads',
            group: 'local',
            driver: 'LocalFileSystem',
            path: '/tmp/uploads',
            urlPrefix: 'https://cdn.example.com/uploads',
        );

        // 1. URL-encoded Unicode + space filename matches filesystem path
        $encodedRefs = $checker->findUsages($profile, $volume, 'promo/yaz kampanyası.jpg', false);
        self::assertCount(1, $encodedRefs);

        // 2. Trailing slash on folder path still matches nested assets
        $folderRefs = $checker->findUsages($profile, $volume, 'promo/', true);
        self::assertCount(1, $folderRefs);

        // 3. Non-media bannerUrl='/promo' does NOT trigger false positive for unrelated folder
        $unrelatedStorage = new InMemoryMenuStorage();
        $unrelatedStorage->save(new MenuDefinition(
            code: 'links_only',
            name: 'Links',
            items: [
                new MenuItemNode('l1', 'custom', 'Link', '/promo', extra: ['bannerUrl' => '/promo']),
            ],
        ));
        $unrelatedChecker = new MenuBuilderAssetUsageChecker($unrelatedStorage);
        self::assertSame([], $unrelatedChecker->findUsages($profile, $volume, 'promo', true));

        // 4. TreeSerializer preserves 1500-char signed CDN URLs; TreeValidator rejects >2048-char extra image URLs
        $longValidUrl = 'https://cdn.example.com/signed/' . str_repeat('a', 1450) . '.webp';
        $serializer = new TreeSerializer();
        $denorm = $serializer->denormalizeItems([[
            'id' => 'signed-1',
            'type' => 'custom',
            'label' => 'Signed',
            'url' => '/signed',
            'extra' => ['bannerImage' => $longValidUrl],
        ]]);
        self::assertSame($longValidUrl, $denorm[0]->extra['bannerImage']);

        $tooLongRejected = false;
        try {
            (new TreeValidator())->validate([
                new MenuItemNode('too-long', 'custom', 'Too Long', '/ok', extra: [
                    'bannerImage' => 'https://cdn.example.com/' . str_repeat('x', 2050),
                ]),
            ]);
        } catch (InvalidMenuTreeException) {
            $tooLongRejected = true;
        }
        self::assertTrue($tooLongRejected);

        // 5. MenuManager::saveRawTree sanitizes control chars in name & discardDraft enforces expectedVersion
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver([]), new MenuSecurityChecker());
        $saved = $manager->saveRawTree('clean_menu', [], "Clean\r\nTitle\x00", 4);
        self::assertSame('Clean Title', $saved->name);

        $drafted = $manager->saveRawTree('clean_menu', [['id' => 'd1', 'type' => 'custom', 'label' => 'Draft', 'url' => '/d']], null, 4, null, null, false, true);
        $conflictThrown = false;
        try {
            $manager->discardDraft('clean_menu', null, 'stale-version-hash');
        } catch (MenuVersionConflictException) {
            $conflictThrown = true;
        }
        self::assertTrue($conflictThrown);
        $discarded = $manager->discardDraft('clean_menu', null, $drafted->getVersionHash());
        self::assertNotNull($discarded);

        // 6. Atomic insertIfAbsent prevents TOCTOU overwrite on both DBAL and JSON storage
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbalStorage = new DoctrineDbalMenuStorage($conn, $serializer);
        $m1 = new MenuDefinition('atomic_db', 'First');
        $m2 = new MenuDefinition('atomic_db', 'Second');
        self::assertTrue($dbalStorage->insertIfAbsent($m1));
        self::assertFalse($dbalStorage->insertIfAbsent($m2));
        self::assertSame('First', $dbalStorage->find('atomic_db')?->name);

        $tmpDir = sys_get_temp_dir() . '/lmb_r18_' . bin2hex(random_bytes(4));
        try {
            $jsonStorage = new JsonFileMenuStorage($tmpDir, $serializer);
            self::assertTrue($jsonStorage->insertIfAbsent($m1));
            self::assertFalse($jsonStorage->insertIfAbsent($m2));
            self::assertSame('First', $jsonStorage->find('atomic_db')?->name);
        } finally {
            foreach (glob($tmpDir . '/*.json') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function testRound19QueryOnlyUrlsFullCdnUsageCheckerAndDiscardConflictCode(): void
    {
        $serializer = new TreeSerializer();
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: 'cdn_menu',
            name: 'CDN Menu',
            items: [
                new MenuItemNode(
                    id: 'cdn-1',
                    type: 'custom',
                    label: 'CDN Banner',
                    url: '?page=2&sort=asc',
                    extra: [
                        'bannerImage' => 'https://cdn.example.com/uploads/promo/hero.jpg',
                        'bannerUrl' => '?lang=en',
                        'bannerCta' => 'Switch',
                    ],
                ),
            ],
        ));

        // 1. Full https:// URL in bannerImage matches urlPrefix='https://cdn.example.com/uploads' without collapsing ://
        $checker = new MenuBuilderAssetUsageChecker($storage);
        $profile = $this->makeFileManagerProfile('default', true);
        $volume = new VolumeConfig(
            name: 'cdn',
            label: 'CDN',
            group: 'cloud',
            driver: 'S3',
            path: null,
            urlPrefix: 'https://cdn.example.com/uploads',
        );
        self::assertCount(1, $checker->findUsages($profile, $volume, 'promo/hero.jpg', false));

        // 2. Twig _link.html.twig and mega.html.twig preserve query-only relative URLs (?page=2, ?lang=en)
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver([]), new MenuSecurityChecker());
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension(new MenuBuilderExtension($manager, new RequestStack()));

        $navbarHtml = $twig->render('@LiveUXMenuBuilder/render/navbar.html.twig', [
            'code' => 'cdn_menu',
            'items' => $manager->getRenderableItems('cdn_menu'),
            'options' => [],
        ]);
        self::assertStringContainsString('href="?page=2&amp;sort=asc"', $navbarHtml);

        $megaHtml = $twig->render('@LiveUXMenuBuilder/render/mega.html.twig', [
            'code' => 'cdn_menu',
            'items' => $manager->getRenderableItems('cdn_menu'),
            'options' => [],
        ]);
        self::assertStringContainsString('href="?lang=en"', $megaHtml);

        // 3. MenuBuilderApiController discardDraft conflict returns 'code' => 'version_conflict'
        $manager->saveRawTree('cdn_menu', [['id' => 'd1', 'type' => 'custom', 'label' => 'Draft', 'url' => '/d']], null, 4, null, null, false, true);
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: new MenuSecurityChecker(editorRole: ''),
        );
        $req = Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'code' => 'cdn_menu',
            'discardDraft' => true,
            'expectedVersion' => 'outdated-hash',
        ], \JSON_THROW_ON_ERROR));
        $res = $controller->save($req);
        self::assertSame(Response::HTTP_CONFLICT, $res->getStatusCode());
        $decoded = json_decode((string) $res->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('version_conflict', $decoded['code'] ?? null);
    }

    public function testRound20JsonCaseIsolationMalformedHttpUrlsAndEmptyUlGuard(): void
    {
        // 1. TreeValidator rejects malformed http:/https: without // or with backslash
        self::assertFalse(TreeValidator::isSafeUrl('http:evil.com'));
        self::assertFalse(TreeValidator::isSafeUrl('https:\\evil.com'));
        self::assertFalse(TreeValidator::isSafeUrl('http:/evil.com'));
        self::assertTrue(TreeValidator::isSafeUrl('https://example.com/ok'));
        self::assertTrue(TreeValidator::isSafeUrl('?page=2'));

        // 2. JsonFileMenuStorage exact case-sensitive identity checks (prevents Windows/macOS aliasing)
        $serializer = new TreeSerializer();
        $tmpDir = sys_get_temp_dir() . '/lmb_r20_' . bin2hex(random_bytes(4));
        try {
            $jsonStorage = new JsonFileMenuStorage($tmpDir, $serializer);
            $jsonStorage->save(new MenuDefinition('main', 'Lower Main', locale: 'en'));

            self::assertNull($jsonStorage->find('Main', 'en'));
            self::assertNull($jsonStorage->find('main', 'EN'));
            self::assertFalse($jsonStorage->hasCode('Main'));
            $jsonStorage->delete('Main', 'en');
            self::assertNotNull($jsonStorage->find('main', 'en'));
        } finally {
            foreach (glob($tmpDir . '/*.json') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        // 3. Empty menus do not emit empty <ul> tags in navbar, mega, or mobile_accordion templates
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver([]), new MenuSecurityChecker());
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension(new MenuBuilderExtension($manager, new RequestStack()));

        foreach (['navbar', 'mega', 'mobile_accordion'] as $tpl) {
            $html = $twig->render(sprintf('@LiveUXMenuBuilder/render/%s.html.twig', $tpl), [
                'code' => 'empty_menu',
                'items' => [],
                'options' => [],
            ]);
            self::assertStringNotContainsString('<ul', $html, sprintf('Template %s must not render empty <ul>', $tpl));
        }

        // 4. DoctrineDbalMenuStorage runWithSchemaRetry inside an active transaction succeeds cleanly
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, $serializer);
        $conn->beginTransaction();
        self::assertNull($dbal->find('missing_in_tx'));
        $conn->commit();
    }

    public function testRound21BigIntBoundsWarmUpDedupAndEmptyConnectionFallback(): void
    {
        // 1. SourceEntityUrlResolver::warmUpForTree skips already-preloaded IDs on repeat calls
        $batchCalls = [];
        $batchSource = new class($batchCalls) implements BatchResolvableMenuSourceInterface {
            /**
             * @param list<list<string>> $batchCalls
             */
            public function __construct(private array &$batchCalls)
            {
            }

            public function getKey(): string
            {
                return 'article';
            }

            public function getLabel(): string
            {
                return 'Articles';
            }

            public function getIcon(): string
            {
                return 'file-text';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20, ?string $locale = null): MenuSourceResult
            {
                return new MenuSourceResult([], 0, $page, false);
            }

            public function resolveItem(string $entityId, ?string $locale = null): ?MenuSourceItem
            {
                return $entityId === 'missing'
                    ? null
                    : new MenuSourceItem($entityId, 'Article ' . $entityId, '/articles/' . $entityId);
            }

            public function resolveItems(array $entityIds, ?string $locale = null): array
            {
                $this->batchCalls[] = $entityIds;
                $items = [];
                foreach ($entityIds as $id) {
                    if ($id !== 'missing') {
                        $items[] = new MenuSourceItem($id, 'Article ' . $id, '/articles/' . $id);
                    }
                }

                return $items;
            }
        };

        $registry = new MenuSourceRegistry([$batchSource]);
        $resolver = new SourceEntityUrlResolver($registry);

        $firstMenu = [
            new MenuItemNode(id: 'n1', type: 'article', label: 'A1', entityId: '1'),
            new MenuItemNode(id: 'n2', type: 'article', label: 'Missing', entityId: 'missing'),
        ];
        $secondMenu = [
            new MenuItemNode(id: 'n3', type: 'article', label: 'A1 again', entityId: '1'),
            new MenuItemNode(id: 'n4', type: 'article', label: 'Missing again', entityId: 'missing'),
            new MenuItemNode(id: 'n5', type: 'article', label: 'A2 new', entityId: '2'),
        ];

        $resolver->warmUpForTree($firstMenu);
        $resolver->warmUpForTree($secondMenu);
        $resolver->warmUpForTree($secondMenu);

        self::assertSame([['1', 'missing'], ['2']], $batchCalls);
        self::assertSame('/articles/1', $resolver->resolve($firstMenu[0]));
        self::assertSame('/articles/2', $resolver->resolve($secondMenu[2]));
        self::assertSame(SourceEntityUrlResolver::UNRESOLVED_SENTINEL, $resolver->resolve($firstMenu[1]));

        // 2. AbstractDoctrineMenuSource signed 64-bit BIGINT bounds validation
        $bigIntCheck = new \ReflectionMethod(AbstractDoctrineMenuSource::class, 'isValidSignedBigInt');
        self::assertTrue((bool) $bigIntCheck->invoke(null, '0'));
        self::assertTrue((bool) $bigIntCheck->invoke(null, '9223372036854775807'));
        self::assertTrue((bool) $bigIntCheck->invoke(null, '-9223372036854775808'));
        self::assertTrue((bool) $bigIntCheck->invoke(null, '0000000000000000042'));
        self::assertFalse((bool) $bigIntCheck->invoke(null, '9223372036854775808'));
        self::assertFalse((bool) $bigIntCheck->invoke(null, '-9223372036854775809'));
        self::assertFalse((bool) $bigIntCheck->invoke(null, '9999999999999999999'));
        self::assertFalse((bool) $bigIntCheck->invoke(null, '123abc'));

        // 3. MenuBuilderBundle trims whitespace-only storage.connection and falls back to default Connection::class
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', ['DoctrineBundle' => 'Doctrine\\Bundle\\DoctrineBundle\\DoctrineBundle']);
        $instanceof = [];
        $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 3) . '/config'));
        $configurator = new ContainerConfigurator($container, $loader, $instanceof, __FILE__, __FILE__);
        $bundle = new MenuBuilderBundle();
        $bundle->loadExtension([
            'storage' => [
                'driver' => 'doctrine_dbal',
                'connection' => '   ',
                'table_prefix' => 'liveux_mb_',
                'auto_create_tables' => true,
            ],
            'cache' => ['enabled' => false],
            'security' => ['role' => 'ROLE_ADMIN'],
            'admin' => [
                'route_prefix' => '/admin/menu-builder',
                'max_depth' => 4,
                'allow_menu_management' => true,
            ],
            'knp_menu' => ['enabled' => false],
            'ux_icons' => ['enabled' => false],
            'file_manager' => ['enabled' => false],
            'menus' => [],
            'extra_fields' => [],
            'locales' => [],
            'templates' => [],
        ], $configurator, $container);

        $storageDef = $container->getDefinition(DoctrineDbalMenuStorage::class);
        $connArg = $storageDef->getArgument('$connection');
        self::assertInstanceOf(Reference::class, $connArg);
        self::assertSame(Connection::class, (string) $connArg);
    }

    public function testRound22SaveAuthZGuardMaxDepthPreservationAndTwigUrlParity(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        // Seed existing menu with custom maxDepth = 2
        $manager->saveRawTree('footer', [
            ['id' => 'f1', 'type' => 'custom', 'label' => 'Privacy', 'url' => '/privacy'],
        ], name: 'Footer', maxDepth: 2);

        // 1. With allowMenuManagement=false, POST /save must NOT mutate name or maxDepth
        $lockedController = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: null,
            allowMenuManagement: false,
        );
        $lockedReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'footer',
            'name' => 'Hijacked Title',
            'maxDepth' => 4,
            'items' => [
                ['id' => 'f1', 'type' => 'custom', 'label' => 'Privacy Policy', 'url' => '/privacy'],
            ],
        ], \JSON_THROW_ON_ERROR));
        $lockedReq->headers->set('Content-Type', 'application/json');
        $lockedRes = $lockedController->save($lockedReq);
        self::assertSame(Response::HTTP_OK, $lockedRes->getStatusCode());

        $afterLocked = $manager->getMenu('footer');
        self::assertNotNull($afterLocked);
        self::assertSame('Footer', $afterLocked->name);
        self::assertSame(2, $afterLocked->maxDepth);

        // 2. With allowMenuManagement=true, omitting maxDepth in POST /save preserves existing maxDepth (2)
        $openController = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: null,
            allowMenuManagement: true,
        );
        $omittedDepthReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'footer',
            'items' => [
                ['id' => 'f1', 'type' => 'custom', 'label' => 'Terms', 'url' => '/terms'],
            ],
        ], \JSON_THROW_ON_ERROR));
        $omittedDepthReq->headers->set('Content-Type', 'application/json');
        $omittedDepthRes = $openController->save($omittedDepthReq);
        self::assertSame(Response::HTTP_OK, $omittedDepthRes->getStatusCode());

        $afterOmitted = $manager->getMenu('footer');
        self::assertNotNull($afterOmitted);
        self::assertSame(2, $afterOmitted->maxDepth);

        // 3. Twig _link.html.twig and mega.html.twig reject https://\evil.com
        $twigLoader = new FilesystemLoader();
        $twigLoader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($twigLoader);
        $twig->addExtension(new MenuBuilderExtension($manager, new RequestStack(), null));

        $maliciousNode = new MenuItemNode(
            id: 'x1',
            type: 'custom',
            label: 'Backslash URL',
            url: 'https://\\evil.com/phish',
            extra: [
                'bannerUrl' => 'https://\\evil.com/banner',
                'bannerImage' => 'https://\\evil.com/img.png',
                'bannerTitle' => 'Promo',
            ],
        );
        $renderedMega = $twig->render('@LiveUXMenuBuilder/render/mega.html.twig', [
            'menu' => new MenuDefinition('promo', 'Promo', [$maliciousNode]),
            'items' => [$maliciousNode],
            'options' => [],
        ]);
        self::assertStringNotContainsString('evil.com', $renderedMega);
        self::assertStringContainsString('href="#"', $renderedMega);
    }

    public function testRound23ComponentMaxDepthEmptyLocaleNormalizationAndInvalidSaveCode422(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        // 1. MenuBuilderComponent::getEffectiveMaxDepth($menu) honors persisted $menu->maxDepth
        $footerMenu = $manager->saveRawTree('footer', [], name: 'Footer', maxDepth: 2);
        $component = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: new TreeSerializer(),
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
            defaultSkin: 'modern',
            defaultMaxDepth: 4,
        );
        $component->code = 'footer';
        self::assertSame(2, $component->getEffectiveMaxDepth($footerMenu));

        // 2. POST /save with invalid code and allowMenuManagement=false returns 422 (never uncaught 500)
        $lockedController = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: null,
            allowMenuManagement: false,
        );
        $badReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'bad code!',
            'items' => [],
        ], \JSON_THROW_ON_ERROR));
        $badReq->headers->set('Content-Type', 'application/json');
        $badRes = $lockedController->save($badReq);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $badRes->getStatusCode());

        // 3. Empty-string locale '' normalizes to null across MenuManager & InMemoryMenuStorage
        $saved = $manager->saveRawTree('global_nav', [
            ['id' => 'g1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
        ], locale: '');
        self::assertNull($saved->locale);
        self::assertTrue($manager->hasMenu('global_nav', null));
        self::assertTrue($manager->hasMenu('global_nav', ''));
        self::assertSame(
            $manager->getMenuEtag('global_nav', null),
            $manager->getMenuEtag('global_nav', ''),
        );
        self::assertNotNull($manager->getMenu('global_nav', null));
        self::assertNotNull($manager->getMenu('global_nav', ''));
    }

    public function testRound24DirectSaveLocaleNormalizationTablePrefixRegexAndMaxDepthCeiling(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        // 1. Direct MenuManager::save() normalizes locale === '' to null
        $directSaved = $manager->save(new MenuDefinition('direct_nav', 'Direct', [], 4, ''));
        self::assertNull($directSaved->locale);
        $reloaded = $manager->getMenu('direct_nav', null);
        self::assertNotNull($reloaded);
        self::assertSame($directSaved->getVersionHash(), $reloaded->getVersionHash());

        // 2. Digit-leading table_prefix is rejected by DoctrineDbalMenuStorage
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $threwOnDigitPrefix = false;
        try {
            new DoctrineDbalMenuStorage($conn, new TreeSerializer(), '123_');
        } catch (\InvalidArgumentException) {
            $threwOnDigitPrefix = true;
        }
        self::assertTrue($threwOnDigitPrefix);

        // 3. updateMenu preserves existing maxDepth when omitted, and save enforces lowered configuredMaxDepth ceiling
        $manager->saveRawTree('deep_nav', [], name: 'Deep Nav', maxDepth: 6);
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 3,
            iconProvider: null,
            allowMenuManagement: true,
        );

        // Saving a 4-level tree with maxDepth omitted must fail because configuredMaxDepth ceiling is 3
        $deepReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'deep_nav',
            'items' => [
                [
                    'id' => 'd1', 'type' => 'custom', 'label' => 'L1', 'url' => '/1',
                    'children' => [[
                        'id' => 'd2', 'type' => 'custom', 'label' => 'L2', 'url' => '/2',
                        'children' => [[
                            'id' => 'd3', 'type' => 'custom', 'label' => 'L3', 'url' => '/3',
                            'children' => [[
                                'id' => 'd4', 'type' => 'custom', 'label' => 'L4', 'url' => '/4',
                            ]],
                        ]],
                    ]],
                ],
            ],
        ], \JSON_THROW_ON_ERROR));
        $deepReq->headers->set('Content-Type', 'application/json');
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $controller->save($deepReq)->getStatusCode());

        // updateMenu omitting maxDepth preserves existing maxDepth (2) instead of resetting to configuredMaxDepth (3)
        $manager->saveRawTree('shallow_nav', [], name: 'Shallow', maxDepth: 2);
        $updReq = Request::create('/menu/update', 'POST', content: json_encode([
            'code' => 'shallow_nav',
            'name' => 'Shallow Renamed',
        ], \JSON_THROW_ON_ERROR));
        $updReq->headers->set('Content-Type', 'application/json');
        self::assertSame(Response::HTTP_OK, $controller->updateMenu($updReq)->getStatusCode());
        $afterUpd = $manager->getMenu('shallow_nav');
        self::assertNotNull($afterUpd);
        self::assertSame('Shallow Renamed', $afterUpd->name);
        self::assertSame(2, $afterUpd->maxDepth);
    }

    public function testRound25UxIconsKnpRoutesExpressionArityFormAuthZAndAssetUsage(): void
    {
        // 1. UxIconProvider renders Iconify prefixes starting with fa-/icon- (e.g. fa-solid:home) and strips >64-char url(#...) IDs
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturn('<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>');
        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: sys_get_temp_dir(),
            httpClient: null,
            cache: null,
            remoteSearchEnabled: true,
            remotePrefixes: ['fa-solid', 'icon-park'],
        );
        self::assertStringContainsString('<svg', $provider->render('fa-solid:home'));
        self::assertStringContainsString('<svg', $provider->render('icon-park:home'));
        self::assertSame('', $provider->render('fa-home'));

        $sanitizeMethod = new \ReflectionMethod(UxIconProvider::class, 'sanitizeSvgBody');
        $longId = str_repeat('a', 65);
        $sanitizedSvg = $sanitizeMethod->invoke(
            $provider,
            '<path d="M0 0h10v10H0z" fill="url(#' . $longId . ')"/>',
            'lmb_prefix_',
        );
        self::assertIsString($sanitizedSvg);
        self::assertStringNotContainsString($longId, $sanitizedSvg);

        // 2. MenuBuilderAssetUsageChecker avoids cross-volume/site-route false positives and matches decoded urlPrefix
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: 'main',
            name: 'Main',
            items: [
                new MenuItemNode(
                    id: 'p1',
                    type: 'custom',
                    label: 'Products',
                    url: '/products/shoes',
                    extra: [
                        'bannerImage' => '/uploads/my media/hero.jpg',
                        'externalImg' => 'https://other.example/logo.png',
                    ],
                ),
            ],
        ));
        $usageChecker = new MenuBuilderAssetUsageChecker($storage, [
            'externalImg' => ['type' => 'image'],
        ]);
        $profile = $this->makeFileManagerProfile('default', true);
        $uploadsVol = new VolumeConfig(
            name: 'uploads',
            label: 'Uploads',
            group: 'local',
            driver: 'LocalFileSystem',
            path: '/tmp/uploads',
            urlPrefix: '/uploads',
        );
        self::assertSame([], $usageChecker->findUsages($profile, $uploadsVol, 'products', true));
        self::assertSame([], $usageChecker->findUsages($profile, $uploadsVol, 'logo.png', false));

        $encodedVol = new VolumeConfig(
            name: 'media',
            label: 'Media',
            group: 'local',
            driver: 'LocalFileSystem',
            path: '/tmp/media',
            urlPrefix: '/uploads/my%20media',
        );
        self::assertCount(1, $usageChecker->findUsages($profile, $encodedVol, 'hero.jpg', false));

        // 3. KnpMenuFactoryBridge populates extras['routes'] for KnpMenu RouteVoter
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $storage->save(new MenuDefinition(
            code: 'knp_routes',
            name: 'KNP Routes',
            items: [
                new MenuItemNode(
                    id: 'c1',
                    type: 'route',
                    label: 'Contact',
                    url: '/contact/7',
                    route: 'app_contact',
                    routeParams: ['id' => 7],
                ),
            ],
        ));
        $knpBridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $knpBridge->createMenu('knp_routes');
        $knpChild = $knpRoot->getChild('c1');
        self::assertNotNull($knpChild);
        self::assertSame([['route' => 'app_contact', 'parameters' => ['id' => 7]]], $knpChild->getExtra('routes'));

        // 4. MenuExpressionEvaluator validates function argument arity
        $evaluator = new MenuExpressionEvaluator(null, null, null);
        if ($evaluator->isAvailable()) {
            foreach (["is_authenticated('ROLE_ADMIN')", "is_guest('ROLE_ADMIN')", 'is_granted()', "is_granted('ROLE_USER', 'ROLE_ADMIN')"] as $badExpr) {
                $threw = false;
                try {
                    $evaluator->validateExpression($badExpr);
                } catch (InvalidMenuTreeException) {
                    $threw = true;
                }
                self::assertTrue($threw, 'Expected arity rejection for: ' . $badExpr);
            }
            $evaluator->validateExpression("is_granted('ROLE_ADMIN') and is_authenticated()");
        }

        // 5. MenuSecurityChecker::getCacheContextKey includes token class
        $tokenStorage = new TokenStorage();
        $user = new InMemoryUser('alice', 'pw', ['ROLE_USER']);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
        $secChecker = new MenuSecurityChecker(null, 'ROLE_ADMIN', $tokenStorage);
        self::assertStringStartsWith(UsernamePasswordToken::class . "\0", $secChecker->getCacheContextKey());

        // 6. MenuBuilderType forces disabled=true when securityChecker->canEdit() is false (preserves data & blocks forged POST)
        $denyAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $denyAuth->method('isGranted')->willReturn(false);
        $denyChecker = new MenuSecurityChecker($denyAuth, 'ROLE_ADMIN');
        $existingJson = json_encode([['id' => 'keep1', 'type' => 'custom', 'label' => 'Keep Me', 'url' => '/keep']], \JSON_THROW_ON_ERROR);
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new MenuBuilderType(securityChecker: $denyChecker))
            ->getFormFactory();
        $form = $formFactory->create(MenuBuilderType::class, $existingJson);
        self::assertTrue($form->isDisabled());
        $form->submit('[]');
        self::assertSame($existingJson, $form->getData());
    }

    public function testRound26NumericKeyTypeSafetyWarmUpExceptionRecoveryBasePathAndHubProfiler(): void
    {
        // 1. MenuBuilderAssetUsageChecker handles numeric URL segments & numeric folder names without TypeError
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: '123',
            name: 'Numeric Code Menu',
            items: [
                new MenuItemNode(
                    id: 'num1',
                    type: 'custom',
                    label: 'Year 2026',
                    url: '/2026',
                    icon: '404',
                    extra: ['promoUrl' => '/2026'],
                ),
            ],
        ));
        $usageChecker = new MenuBuilderAssetUsageChecker($storage, ['promoUrl' => ['type' => 'url']]);
        $profile = $this->makeFileManagerProfile('default', true);
        $rootVol = new VolumeConfig('root', 'Root', 'local', 'LocalFileSystem', '/tmp', '');
        $matches = $usageChecker->findUsages($profile, $rootVol, '2026', true);
        self::assertCount(1, $matches);

        // 2. MenuIconFinder & IconNameHelper return string '404' (never int 404)
        $finder = new MenuIconFinder($storage);
        $foundIcons = iterator_to_array($finder->icons());
        self::assertSame(['404'], $foundIcons);

        $iconProv = $this->createStub(IconProviderInterface::class);
        $iconProv->method('isAvailable')->willReturn(true);
        $iconProv->method('isIconLocked')->willReturn(true);
        $iconProv->method('warmAndRender')->willReturn('<svg><path d="M0 0"/></svg>');
        $stored123 = $storage->find('123');
        self::assertNotNull($stored123);
        $bootstrap = IconNameHelper::collectBootstrapIcons($stored123->items, $iconProv);
        self::assertSame(['404'], $bootstrap['locked']);

        // 3. MenuCacheDoctrineListener handles numeric menu codes + leading-backslash FQCN without TypeError
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $versionBefore = $manager->getRuntimeVersion();
        $listener = new MenuCacheDoctrineListener($manager, [
            '\\' . DummyCachedEntity::class => ['123'],
        ]);
        $listener->handleEntity(new DummyCachedEntity());
        self::assertGreaterThan($versionBefore, $manager->getRuntimeVersion());

        // 4. SourceEntityUrlResolver does not poison preloadedItems with null if resolveItems() throws once
        $flakySource = new class implements BatchResolvableMenuSourceInterface {
            public int $calls = 0;

            public function getKey(): string
            {
                return 'flaky';
            }

            public function getLabel(): string
            {
                return 'Flaky';
            }

            public function getIcon(): string
            {
                return 'alert';
            }

            public function getBadgeColor(): string
            {
                return '#ef4444';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20, ?string $locale = null): MenuSourceResult
            {
                return new MenuSourceResult([], 0, $page, false);
            }

            public function resolveItem(string $entityId, ?string $locale = null): ?MenuSourceItem
            {
                return $entityId === 'missing'
                    ? null
                    : new MenuSourceItem($entityId, 'Recovered', '/recovered/' . $entityId);
            }

            public function resolveItems(array $entityIds, ?string $locale = null): array
            {
                ++$this->calls;
                if ($this->calls === 1) {
                    throw new \RuntimeException('Transient DB error');
                }

                return [new MenuSourceItem('99', 'Recovered', '/recovered/99')];
            }
        };
        $flakyNode = new MenuItemNode(id: 'f1', type: 'flaky', label: 'Flaky', entityId: '99');
        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$flakySource]));
        $caught = false;
        try {
            $resolver->warmUpForTree([$flakyNode]);
        } catch (\RuntimeException) {
            $caught = true;
        }
        self::assertTrue($caught);
        self::assertSame('/recovered/99', $resolver->resolve($flakyNode));

        // 5. MenuBuilderExtension::isNodeActive matches basePath-prefixed URL via front controller (/sub/index.php/about)
        $reqStack = new RequestStack();
        $reqStack->push(Request::create('/sub/index.php/about', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/sub/index.php',
            'SCRIPT_FILENAME' => '/var/www/sub/index.php',
        ]));
        $ext = new MenuBuilderExtension($manager, $reqStack, null);
        self::assertTrue($ext->isNodeActive(new MenuItemNode(id: 'b1', type: 'custom', label: 'About', url: '/sub/about'), false));

        // 6. LiveUXHubDataCollector maps metric statuses and drops arbitrary injected CSS classes
        $hub = new LiveUXHubDataCollector();
        $normMethod = new \ReflectionMethod(LiveUXHubDataCollector::class, 'normalizeMetrics');
        $normalizedMetrics = $normMethod->invoke($hub, [
            ['label' => 'Errors', 'value' => '2', 'status' => 'error'],
            ['label' => 'Warn', 'value' => '1', 'status' => 'warning'],
            ['label' => 'Ok', 'value' => '0', 'status' => 'success'],
            ['label' => 'Bad', 'value' => 'x', 'status' => 'evil injected-class'],
        ]);
        self::assertIsArray($normalizedMetrics);
        self::assertCount(4, $normalizedMetrics);
        self::assertIsArray($normalizedMetrics[0]);
        self::assertIsArray($normalizedMetrics[1]);
        self::assertIsArray($normalizedMetrics[2]);
        self::assertIsArray($normalizedMetrics[3]);
        self::assertSame('red', $normalizedMetrics[0]['status'] ?? null);
        self::assertSame('yellow', $normalizedMetrics[1]['status'] ?? null);
        self::assertSame('green', $normalizedMetrics[2]['status'] ?? null);
        self::assertArrayNotHasKey('status', $normalizedMetrics[3]);
    }

    public function testRound27NumericKeysJsonObjectMapsZeroBadgeAndRouteSource(): void
    {
        $checker = new MenuSecurityChecker(null, '');
        $storage = new InMemoryMenuStorage();
        $registry = new MenuSourceRegistry();
        $resolver = new SourceEntityUrlResolver($registry);
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$resolver]),
            securityChecker: $checker,
            sourceRegistry: $registry,
        );

        // 1. Numeric item type '123' with entityId does not crash warmUpForTree() or save()
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: $registry,
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: 4,
        );
        $saveReq = Request::create('/save', 'POST', content: json_encode([
            'code' => 'main',
            'items' => [
                ['id' => '0', 'type' => '123', 'label' => 'Num Type', 'url' => '/', 'entityId' => '42', 'badge' => '0'],
            ],
        ], \JSON_THROW_ON_ERROR));
        $saveReq->headers->set('Content-Type', 'application/json');
        $saveRes = $controller->save($saveReq);
        self::assertSame(Response::HTTP_OK, $saveRes->getStatusCode());

        // 2. Empty staleLabels encodes as JSON object {} (never JSON array [])
        self::assertStringContainsString('"staleLabels":{}', (string) $saveRes->getContent());

        // 3. RouteMenuSource handles numeric route name '404' without TypeError
        $routeCol = new RouteCollection();
        $routeCol->add('404', new Route('/not-found'));
        $routeCol->add('app_home', new Route('/home'));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routeCol);
        $router->method('generate')->willReturnCallback(static fn (string $name): string => '/' . $name);
        $routeSource = new RouteMenuSource($router);
        $routeResult = $routeSource->search();
        self::assertCount(2, $routeResult->items);

        // 4. TreeValidator throws InvalidMenuTreeException (not TypeError) on numeric attribute key; KnpMenu skips it safely
        /** @var array<string, string> $numericAttrs */
        $numericAttrs = array_combine(['123'], ['bad']);
        $numAttrNode = new MenuItemNode(
            id: 'attr1',
            type: 'custom',
            label: 'Num Attr',
            url: '/ok',
            attributes: $numericAttrs,
        );
        $threwInvalid = false;
        try {
            (new TreeValidator())->validate([$numAttrNode], 4);
        } catch (InvalidMenuTreeException) {
            $threwInvalid = true;
        }
        self::assertTrue($threwInvalid);

        $storage->save(new MenuDefinition('knp_num_attr', 'KNP', [$numAttrNode]));
        $knpBridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $knpBridge->createMenu('knp_num_attr');
        self::assertNotNull($knpRoot->getChild('attr1'));

        // 5. Twig _link.html.twig renders badge "0"
        $twigLoader = new FilesystemLoader();
        $twigLoader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($twigLoader);
        $twig->addExtension(new MenuBuilderExtension($manager, new RequestStack(), null));
        $zeroBadgeNode = new MenuItemNode(id: 'zb1', type: 'custom', label: 'Inbox', url: '/inbox', badge: '0');
        $renderedNav = $twig->render('@LiveUXMenuBuilder/render/navbar.html.twig', [
            'menu' => new MenuDefinition('nav', 'Nav', [$zeroBadgeNode]),
            'items' => [$zeroBadgeNode],
            'options' => [],
        ]);
        self::assertStringContainsString('>0</span>', $renderedNav);
    }

    public function testRound28JsonSerializableMapsNumericExtraKeysAndMissingRoutesGuard(): void
    {
        // 1. TreeSerializer preserves numeric keys ('0', '42', '2025') in extra and routeParams,
        //    and MenuItemNode::jsonSerialize() always encodes maps as JSON objects ({})
        $raw = json_decode(
            '[{"id":"0","type":"custom","label":"0","url":"/0","route":"app_home","routeParams":{"0":"rp0","42":"rp42"},"extra":{"0":"/uploads/hero.jpg","2025":"yes"}}]',
            true,
            16,
            \JSON_THROW_ON_ERROR,
        );
        $nodes = (new TreeSerializer())->denormalizeItems($raw);
        self::assertCount(1, $nodes);
        self::assertCount(2, $nodes[0]->extra);
        self::assertCount(2, $nodes[0]->routeParams);

        $encoded = json_encode($nodes, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"extra":{"0":"/uploads/hero.jpg","2025":"yes"}', $encoded);
        self::assertStringContainsString('"routeParams":{"0":"rp0","42":"rp42"}', $encoded);
        self::assertStringContainsString('"attributes":{}', $encoded);

        // 2. MenuBuilderAssetUsageChecker detects asset usage stored under numeric extra key '0'
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('num_extra', 'Num Extra', $nodes));
        /** @var array<string, array<string, mixed>> $numExtraConfig */
        $numExtraConfig = array_combine(['0'], [['type' => 'image', 'label' => 'Hero']]);
        $usageChecker = new MenuBuilderAssetUsageChecker($storage, $numExtraConfig);
        $profile = $this->makeFileManagerProfile('default', true);
        $uploadsVol = new VolumeConfig('uploads', 'Uploads', 'local', 'LocalFileSystem', '/tmp/uploads', '/uploads');
        self::assertCount(1, $usageChecker->findUsages($profile, $uploadsVol, 'hero.jpg', false));

        // 3. MenuBuilderComponent hides menu/locale switchers when bundle routes are not imported
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $missingRouter = $this->createStub(UrlGeneratorInterface::class);
        $missingRouter->method('generate')->willThrowException(new RouteNotFoundException('Route missing'));
        $component = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: new TreeSerializer(),
            urlGenerator: $missingRouter,
            configuredLocales: ['en', 'tr'],
            defaultAllowMenuManagement: true,
        );
        self::assertFalse($component->isMenuManagementEnabled());
        self::assertSame([], $component->getLocaleSummaries(new MenuDefinition('main', 'Main')));
    }

    public function testRound29StableEtagScheduleEtagDynamicSentinelPruningAndSafeInputAttr(): void
    {
        // 1. Authenticated HTTP ETag is stable across distinct TokenInterface instances (no spl_object_id)
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('auth_nav', 'Auth Nav', [
            new MenuItemNode(id: 'a1', type: 'custom', label: 'Dashboard', url: '/dashboard'),
        ]));
        $user = new InMemoryUser('alice', 'pw', ['ROLE_USER', 'ROLE_EDITOR']);
        $ts1 = new TokenStorage();
        $ts1->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER', 'ROLE_EDITOR']));
        $ts2 = new TokenStorage();
        $ts2->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_EDITOR', 'ROLE_USER']));

        $mgr1 = new MenuManager($storage, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker(null, '', $ts1));
        $mgr2 = new MenuManager($storage, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker(null, '', $ts2));
        self::assertSame($mgr1->getMenuEtag('auth_nav'), $mgr2->getMenuEtag('auth_nav'));

        // 2. Public ETag (varyBySecurity: false) respects visibleFrom/visibleUntil schedule
        $storage->save(new MenuDefinition('sched_future', 'Sched', [
            new MenuItemNode(id: 's1', type: 'custom', label: 'Live', url: '/live'),
            new MenuItemNode(id: 's2', type: 'custom', label: 'Future', url: '/future', visibleFrom: '2099-01-01T00:00:00'),
        ]));
        $storage->save(new MenuDefinition('sched_now', 'Sched', [
            new MenuItemNode(id: 's1', type: 'custom', label: 'Live', url: '/live'),
            new MenuItemNode(id: 's2', type: 'custom', label: 'Future', url: '/future', visibleFrom: '2000-01-01T00:00:00'),
        ]));
        $etagFuture = $mgr1->getMenuEtag('sched_future', null, false);
        $etagNow = $mgr1->getMenuEtag('sched_now', null, false);
        self::assertNotSame($etagFuture, $etagNow);

        // 3. Dynamic child resolving to UNRESOLVED_SENTINEL is pruned (never leaks href="__liveux_unresolved__")
        $dynSource = new class implements DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'dyn_cat';
            }

            public function getLabel(): string
            {
                return 'Dyn Cat';
            }

            public function getIcon(): string
            {
                return 'folder';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20, ?string $locale = null): MenuSourceResult
            {
                return new MenuSourceResult([], 0, $page, false);
            }

            public function resolveItem(string $entityId, ?string $locale = null): ?MenuSourceItem
            {
                return $entityId === 'root_ok' ? new MenuSourceItem('root_ok', 'Root', '/root') : null;
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return [
                    new MenuItemNode(id: 'd_missing', type: 'dyn_cat', label: 'Deleted', url: '', route: 'app_cat', entityId: 'deleted_99'),
                    new MenuItemNode(id: 'd_ok', type: 'dyn_cat', label: 'Valid', url: '/valid'),
                ];
            }
        };
        $dynReg = new MenuSourceRegistry([$dynSource]);
        $dynResolver = new SourceEntityUrlResolver($dynReg);
        $dynMgr = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$dynResolver]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $dynReg,
        );
        $storage->save(new MenuDefinition('dyn_menu', 'Dyn', [
            new MenuItemNode(id: 'p1', type: 'dyn_cat', label: 'Root', url: '/root', entityId: 'root_ok', dynamic: true),
        ]));
        $renderedDyn = $dynMgr->getRenderableItems('dyn_menu');
        self::assertCount(1, $renderedDyn);
        self::assertCount(1, $renderedDyn[0]->children);
        self::assertSame('/valid', $renderedDyn[0]->children[0]->url);

        // 4. MenuBuilderComponent::getSafeInputAttributes handles integer keys, bare data-/aria-, and blocks Stimulus target override
        $component = new MenuBuilderComponent(
            menuManager: $mgr1,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: new TreeSerializer(),
            urlGenerator: $this->createStub(UrlGeneratorInterface::class),
        );
        $component->inputAttr = [
            0 => 'ignored-int-key',
            'data-' => 'bare',
            'aria-' => 'bare',
            'data-liveux--menu-builder-target' => 'hijack',
            'data-model' => 'menuJson',
            'aria-describedby' => 'help-1',
        ];
        self::assertSame([
            'data-model' => 'menuJson',
            'aria-describedby' => 'help-1',
        ], $component->getSafeInputAttributes());

        // 5. DoctrineDbalMenuStorage::hasCode works via modifyLimitQuery()
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, new TreeSerializer());
        self::assertFalse($dbal->hasCode('nope'));
        $dbal->save(new MenuDefinition('exists_1', 'Exists'));
        self::assertTrue($dbal->hasCode('exists_1'));
    }

    public function testRound30DeepDraftHasPublishedTransactionalDdlRollbackAndDynamicWarmBudget(): void
    {
        // 1. Depth-7 never-published draft must NOT fail json_decode depth=16 and falsely report published
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, new TreeSerializer());
        $manager = new MenuManager($dbal, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker(null, ''));

        $deepTree = [['id' => 'lvl7', 'type' => 'custom', 'label' => 'L7', 'url' => '/7', 'extra' => ['k' => 'v']]];
        for ($lvl = 6; $lvl >= 1; --$lvl) {
            $deepTree = [['id' => 'lvl' . $lvl, 'type' => 'custom', 'label' => 'L' . $lvl, 'url' => '/' . $lvl, 'children' => $deepTree]];
        }
        $manager->saveRawTree('deep_draft', $deepTree, maxDepth: 7, asDraft: true);
        self::assertFalse($dbal->hasPublishedMenu('deep_draft'));
        self::assertFalse($manager->hasMenu('deep_draft'));

        // 2. Transactional DDL rollback does NOT leave schemaEnsured=true on a fresh DB
        $txConn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $txDbal = new DoctrineDbalMenuStorage($txConn, new TreeSerializer());
        $txConn->beginTransaction();
        $txDbal->save(new MenuDefinition('tx_menu', 'TX'));
        self::assertNotNull($txDbal->find('tx_menu'));
        $txConn->rollBack();
        // Table was rolled back; subsequent find() must recreate schema cleanly without throwing TableNotFoundException
        self::assertNull($txDbal->find('tx_menu'));

        // 3. Dynamic warmup strips children and skips hidden / over-depth / explicit-URL descendants
        $warmedIds = [];
        $dynBatchSource = new class($warmedIds) implements DynamicMenuSourceInterface, BatchResolvableMenuSourceInterface {
            /**
             * @param list<string> $warmedIds
             */
            public function __construct(private array &$warmedIds)
            {
            }

            public function getKey(): string
            {
                return 'dyn_batch';
            }

            public function getLabel(): string
            {
                return 'Dyn Batch';
            }

            public function getIcon(): string
            {
                return 'folder';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20, ?string $locale = null): MenuSourceResult
            {
                return new MenuSourceResult([], 0, $page, false);
            }

            public function resolveItem(string $entityId, ?string $locale = null): ?MenuSourceItem
            {
                if ('' === $entityId) {
                    return null;
                }

                return new MenuSourceItem($entityId, 'Item ' . $entityId, '/items/' . $entityId);
            }

            public function resolveItems(array $entityIds, ?string $locale = null): array
            {
                foreach ($entityIds as $id) {
                    $this->warmedIds[] = $id;
                }

                return array_map(
                    static fn (string $id): MenuSourceItem => new MenuSourceItem($id, 'Item ' . $id, '/items/' . $id),
                    $entityIds,
                );
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return [
                    new MenuItemNode(
                        id: 'd1',
                        type: 'dyn_batch',
                        label: 'Parent',
                        url: '',
                        entityId: '1',
                        children: [
                            new MenuItemNode(id: 'd_hidden', type: 'dyn_batch', label: 'Hidden', url: '', entityId: '99', visible: false),
                            new MenuItemNode(id: 'd_explicit', type: 'dyn_batch', label: 'Explicit', url: '/already-set', entityId: '101'),
                            new MenuItemNode(
                                id: 'd_ok_child',
                                type: 'dyn_batch',
                                label: 'Child',
                                url: '',
                                entityId: '2',
                                children: [
                                    new MenuItemNode(id: 'd_overdepth', type: 'dyn_batch', label: 'Too Deep', url: '', entityId: '100'),
                                ],
                            ),
                        ],
                    ),
                ];
            }
        };
        $dynReg = new MenuSourceRegistry([$dynBatchSource]);
        $dynStorage = new InMemoryMenuStorage();
        $dynStorage->save(new MenuDefinition('dyn_warm', 'Dyn Warm', [
            new MenuItemNode(id: 'root', type: 'dyn_batch', label: 'Root', url: '/root', dynamic: true),
        ], maxDepth: 3));
        $dynMgr = new MenuManager(
            storage: $dynStorage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($dynReg)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $dynReg,
        );
        $dynMgr->getRenderableItems('dyn_warm');
        self::assertSame(['1', '2'], $warmedIds);
    }

    public function testRound11SecurityExpressionEvictionEtagUrlStorageAndPriorityOrder(): void
    {
        // 1. MenuExpressionEvaluator eviction must NOT reindex numeric string keys ('1' -> '0')
        $evaluator = new MenuExpressionEvaluator();
        if ($evaluator->isAvailable()) {
            self::assertTrue($evaluator->evaluate('1'));
            for ($i = 0; $i < 205; ++$i) {
                $evaluator->evaluate(sprintf("locale == 'l%d'", $i));
            }
            self::assertFalse($evaluator->evaluate('0'), 'Numeric key "0" must never inherit cached AST of "1" after cache eviction');
        }

        // 2. TreeValidator::isSafeUrl rejects leading/trailing NUL/CRLF and entity-encoded '#' when allowFragmentOnly=false
        self::assertFalse(TreeValidator::isSafeUrl("\x00https://example.com"));
        self::assertFalse(TreeValidator::isSafeUrl("https://example.com\r\n"));
        self::assertFalse(TreeValidator::isSafeUrl('&#35;section', false, false));

        // 3. InMemoryMenuStorage isolates global menu (locale=null) from literal locale '_default' and supports findAll('')
        $mem = new InMemoryMenuStorage();
        $mem->save(new MenuDefinition('main', 'Global', [], locale: null));
        $mem->save(new MenuDefinition('main', 'Underscore Default', [], locale: '_default'));
        self::assertSame('Global', $mem->find('main', null)?->name);
        self::assertSame('Underscore Default', $mem->find('main', '_default')?->name);
        self::assertCount(1, $mem->findAll(''));
        self::assertSame('Global', $mem->findAll('')[0]->name);

        // 4. MenuSourceRegistry preserves highest-priority (first-yielded) source on key collision
        $highSrc = $this->createStub(MenuSourceInterface::class);
        $highSrc->method('getKey')->willReturn('app_route');
        $lowSrc = $this->createStub(MenuSourceInterface::class);
        $lowSrc->method('getKey')->willReturn('app_route');
        $registry = new MenuSourceRegistry([$highSrc, $lowSrc]);
        self::assertSame($highSrc, $registry->get('app_route'));

        // 5. MenuManager::getMenuEtag varies by security context and invalidates negative caches on O(1) invalidateAllCaches()
        $cache = new ArrayAdapter();
        $storage = new InMemoryMenuStorage();
        $authAdmin = $this->createStub(AuthorizationCheckerInterface::class);
        $authAdmin->method('isGranted')->willReturnCallback(static fn (mixed $attr): bool => $attr === 'ROLE_ADMIN');
        $authGuest = $this->createStub(AuthorizationCheckerInterface::class);
        $authGuest->method('isGranted')->willReturn(false);

        $storage->save(new MenuDefinition('nav', 'Nav', [
            new MenuItemNode('pub', 'custom', 'Home', '/'),
            new MenuItemNode('adm', 'custom', 'Admin', '/admin', roles: ['ROLE_ADMIN']),
        ]));

        $mgrAdmin = new MenuManager($storage, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker($authAdmin, ''), null, $cache, 3600);
        $mgrGuest = new MenuManager($storage, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker($authGuest, ''), null, $cache, 3600);
        self::assertNotSame($mgrAdmin->getMenuEtag('nav'), $mgrGuest->getMenuEtag('nav'));

        // Negative existence cache for 'promo' must clear on O(1) invalidateAllCaches()
        self::assertFalse($mgrGuest->hasMenu('promo'));
        $storage->save(new MenuDefinition('promo', 'Promo', [new MenuItemNode('p1', 'custom', 'Deal', '/deal')]));
        $mgrGuest->invalidateAllCaches();
        self::assertTrue($mgrGuest->hasMenu('promo'));
    }

    public function testRound12Sweep2RegressionsAndHardening(): void
    {
        // 1. SourceEntityUrlResolver must NOT overwrite entityId '1' when resolveItems() returns a 0-indexed list
        $positionalSource = new class implements BatchResolvableMenuSourceInterface {
            public function getKey(): string
            {
                return 'item';
            }

            public function getLabel(): string
            {
                return 'Items';
            }

            public function getBadgeColor(): string
            {
                return '#000';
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
                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                return [
                    new MenuSourceItem('1', 'One', '/one'),
                    new MenuSourceItem('99', 'Ninety Nine', '/ninety-nine'),
                ];
            }
        };
        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$positionalSource]));
        $node1 = new MenuItemNode('n1', 'item', 'One', '', entityId: '1');
        $node99 = new MenuItemNode('n2', 'item', 'Ninety Nine', '', entityId: '99');
        $resolver->warmUpForTree([$node1, $node99]);
        self::assertSame('/one', $resolver->resolve($node1), 'Positional index 1 must never clobber entityId "1"');
        self::assertSame('/ninety-nine', $resolver->resolve($node99));

        // 2. MenuExpressionEvaluator fails closed on is_guest() without AuthorizationChecker & rejects >255-char expressions
        $evaluator = new MenuExpressionEvaluator();
        if ($evaluator->isAvailable()) {
            self::assertFalse($evaluator->evaluate('is_guest()'));
            $longExpr = "locale == '" . str_repeat('a', 260) . "'";
            self::assertFalse($evaluator->evaluate($longExpr));
            try {
                $evaluator->validateExpression($longExpr);
                self::fail('Expected InvalidMenuTreeException for >255 char expression');
            } catch (InvalidMenuTreeException) {
                // Expected
            }
        }

        // 3. TreeSerializer preserves >2048 extra URLs so TreeValidator rejects them; extra color/select/control chars validated
        $serializer = new TreeSerializer();
        $validator = new TreeValidator(extraFields: [
            'accent' => ['label' => 'Accent', 'type' => 'color'],
            'layout' => ['label' => 'Layout', 'type' => 'select', 'options' => ['grid' => 'Grid', 'list' => 'List']],
        ]);
        $oversizedNodes = $serializer->denormalizeItems([
            ['id' => 'u1', 'type' => 'custom', 'label' => 'Banner', 'url' => '/ok', 'extra' => ['bannerUrl' => 'https://example.com/' . str_repeat('a', 2060)]],
        ]);
        try {
            $validator->validate($oversizedNodes);
            self::fail('Expected InvalidMenuTreeException for >2048 extra.bannerUrl');
        } catch (InvalidMenuTreeException) {
            // Expected
        }
        try {
            $validator->validate([new MenuItemNode('c1', 'custom', 'Color', '/c', extra: ['accent' => 'red;background:url(x)'])]);
            self::fail('Expected InvalidMenuTreeException for invalid extra hex color');
        } catch (InvalidMenuTreeException) {
            // Expected
        }
        try {
            $validator->validate([new MenuItemNode('s1', 'custom', 'Select', '/s', extra: ['layout' => 'injected'])]);
            self::fail('Expected InvalidMenuTreeException for invalid extra select option');
        } catch (InvalidMenuTreeException) {
            // Expected
        }

        // 4. MenuBuilderApiController blocks Sec-Fetch-Site: cross-site / same-site on GET endpoints and serializes /save maps as JSON objects
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker(null, ''));
        $controller = new MenuBuilderApiController($manager, new MenuSourceRegistry(), new MenuSecurityChecker(null, ''));

        $crossGet = Request::create('/icons/preview?name=lucide:home', 'GET');
        $crossGet->headers->set('Sec-Fetch-Site', 'cross-site');
        self::assertSame(Response::HTTP_FORBIDDEN, $controller->previewIcon($crossGet)->getStatusCode());

        $sameSiteGet = Request::create('/menu/main', 'GET');
        $sameSiteGet->headers->set('Sec-Fetch-Site', 'same-site');
        self::assertSame(Response::HTTP_FORBIDDEN, $controller->loadMenu('main', $sameSiteGet)->getStatusCode());

        $saveReq = Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'code' => 'main',
            'items' => [['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/']],
        ], \JSON_THROW_ON_ERROR));
        $saveResp = $controller->save($saveReq);
        self::assertSame(Response::HTTP_OK, $saveResp->getStatusCode());
        $rawSaveJson = (string) $saveResp->getContent();
        self::assertStringContainsString('"attributes":{}', $rawSaveJson);
        self::assertStringContainsString('"extra":{}', $rawSaveJson);

        // 5. DoctrineDbalMenuStorage::hasPublishedMenu respects neverPublished drafts without hydrating items_json
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, $serializer);
        $dbal->save(new MenuDefinition('draft_only', 'Draft', [], metadata: ['neverPublished' => true]));
        self::assertFalse($dbal->hasPublishedMenu('draft_only'));
        $dbal->save(new MenuDefinition('live_one', 'Live', [new MenuItemNode('l1', 'custom', 'L', '/l')]));
        self::assertTrue($dbal->hasPublishedMenu('live_one'));
        $dbal->reset();
        self::assertTrue($dbal->hasPublishedMenu('live_one'));

        // 6. UxIconProvider blocks Windows reserved names in render() and refuses lockIcon() when allowLock=false
        $rendererCalls = 0;
        $renderer = new class($rendererCalls) implements IconRendererInterface {
            public function __construct(private int &$calls)
            {
            }

            /**
             * @param array<string, mixed> $attributes
             */
            public function renderIcon(string $name, array $attributes = []): string
            {
                ++$this->calls;

                return '<svg></svg>';
            }
        };
        $tmpIconDir = sys_get_temp_dir() . '/lmb_r12_icons_' . bin2hex(random_bytes(4));
        mkdir($tmpIconDir . '/lucide', 0755, true);
        file_put_contents($tmpIconDir . '/lucide/home.svg', '<svg viewBox="0 0 24 24"></svg>');
        try {
            $iconProvider = new UxIconProvider($renderer, $tmpIconDir, new MockHttpClient(), null, true, ['Lucide'], false);
            self::assertSame('', $iconProvider->render('CON'));
            self::assertSame('', $iconProvider->render('lucide:NUL'));
            self::assertSame(0, $rendererCalls);
            self::assertFalse($iconProvider->lockIcon('lucide:home')['locked'], 'lockIcon must fail when allowLock=false even if already on disk');
        } finally {
            @unlink($tmpIconDir . '/lucide/home.svg');
            @rmdir($tmpIconDir . '/lucide');
            @rmdir($tmpIconDir);
        }

        // 7. MenuBuilderComponent::getInstanceId is deterministic when inputId is set (LiveComponent Morphdom stability)
        $compA = new MenuBuilderComponent($manager, new MenuSourceRegistry(), $serializer, $this->createStub(UrlGeneratorInterface::class));
        $compA->inputId = 'page_menu_items';
        $compB = new MenuBuilderComponent($manager, new MenuSourceRegistry(), $serializer, $this->createStub(UrlGeneratorInterface::class));
        $compB->inputId = 'page_menu_items';
        self::assertSame($compA->getInstanceId(), $compB->getInstanceId());
    }

    public function testRound13Sweep3RedTeamCacheRoutingModelsValidatorAndStorage(): void
    {
        // 1. SourceEntityUrlResolver sparse filtered positional array [0 => Item('42'), 2 => Item('99')] must NOT poison deleted ID '2'
        $sparseSource = new class implements BatchResolvableMenuSourceInterface {
            public function getKey(): string
            {
                return 'doc';
            }

            public function getLabel(): string
            {
                return 'Docs';
            }

            public function getBadgeColor(): string
            {
                return '#000';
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
                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                return [
                    0 => new MenuSourceItem('42', 'Forty Two', '/42'),
                    2 => new MenuSourceItem('99', 'Ninety Nine', '/99'),
                ];
            }
        };
        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$sparseSource]));
        $deletedNode = new MenuItemNode('d2', 'doc', 'Deleted', '', entityId: '2');
        $liveNode42 = new MenuItemNode('d42', 'doc', 'Forty Two', '', entityId: '42');
        $liveNode99 = new MenuItemNode('d99', 'doc', 'Ninety Nine', '', entityId: '99');
        $resolver->warmUpForTree([$deletedNode, $liveNode42, $liveNode99]);
        self::assertSame(SourceEntityUrlResolver::UNRESOLVED_SENTINEL, $resolver->resolve($deletedNode), 'Sparse positional index 2 must never hijack deleted entityId "2"');
        self::assertSame('/42', $resolver->resolve($liveNode42));
        self::assertSame('/99', $resolver->resolve($liveNode99));

        // 2. RouteMenuSource invalidates cached URLs when RequestContext changes (e.g. locale switch in sub-request)
        $routeCtx = new \Symfony\Component\Routing\RequestContext();
        $routeCtx->setParameter('_locale', 'en');
        $routeCollection = new RouteCollection();
        $routeCollection->add('app_about', new Route('/{_locale}/about', ['_locale' => 'en']));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($routeCtx);
        $router->method('getRouteCollection')->willReturn($routeCollection);
        $router->method('generate')->willReturnCallback(
            static function (string $name) use ($routeCtx): string {
                $loc = $routeCtx->getParameter('_locale');

                return '/' . (is_string($loc) ? $loc : 'en') . '/about';
            },
        );
        $routeSource = new RouteMenuSource($router);
        $enItem = $routeSource->resolveItem('app_about');
        self::assertNotNull($enItem);
        self::assertSame('/en/about', $enItem->url);
        $routeCtx->setParameter('_locale', 'tr');
        $trItem = $routeSource->resolveItem('app_about');
        self::assertNotNull($trItem);
        self::assertSame('/tr/about', $trItem->url, 'RouteMenuSource must react to RequestContext locale changes');

        // 3. MenuItemNode::jsonSerialize() and MenuBuilderType preserve numeric-key maps as JSON objects
        $numMapNode = (new TreeSerializer())->denormalizeItems([[
            'id' => 'm1',
            'type' => 'custom',
            'label' => 'Zero',
            'url' => '/z',
            'routeParams' => ['0' => 'p0'],
            'extra' => ['0' => 'zero'],
        ]])[0];
        $encodedNode = json_encode($numMapNode, \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"extra":{"0":"zero"}', $encodedNode);
        self::assertStringContainsString('"routeParams":{"0":"p0"}', $encodedNode);

        $factory = Forms::createFormFactoryBuilder()->getFormFactory();
        $form = $factory->create(MenuBuilderType::class, [$numMapNode], ['return_type' => 'json']);
        $viewData = $form->getViewData();
        self::assertIsString($viewData);
        self::assertStringContainsString('"extra":{"0":"zero"}', $viewData);
        $form->submit(json_encode([$numMapNode], \JSON_THROW_ON_ERROR));
        self::assertTrue($form->isValid());
        $submittedData = $form->getData();
        self::assertIsString($submittedData);
        self::assertStringContainsString('"extra":{"0":"zero"}', $submittedData);

        // 4. TreeValidator rejects scalar type confusion (int/bool/float) on url/image/color/select extra fields
        $validator = new TreeValidator(extraFields: [
            'accent' => ['label' => 'Accent', 'type' => 'color'],
            'theme' => ['label' => 'Theme', 'type' => 'select', 'options' => ['light' => 'Light', 'dark' => 'Dark']],
            'promo' => ['label' => 'Promo', 'type' => 'url'],
        ]);
        foreach ([
            ['accent' => 12345],
            ['theme' => true],
            ['promo' => false],
            ['bannerImage' => 999],
        ] as $badExtra) {
            try {
                $validator->validate([new MenuItemNode('e1', 'custom', 'X', '/x', extra: $badExtra)]);
                self::fail('Expected scalar type confusion in extra to be rejected');
            } catch (InvalidMenuTreeException) {
                // Expected
            }
        }

        // 5. JsonFileMenuStorage::find($code, '') returns locale: null matching find($code, null) hash parity, and hasCode('CON') throws
        $tmpDir = sys_get_temp_dir() . '/lmb_r13_json_' . bin2hex(random_bytes(4));
        $jsonStorage = new JsonFileMenuStorage($tmpDir, new TreeSerializer());
        try {
            $jsonStorage->save(new MenuDefinition('main', 'Main', [new MenuItemNode('i1', 'custom', 'H', '/')]));
            $byNull = $jsonStorage->find('main', null);
            $byEmpty = $jsonStorage->find('main', '');
            self::assertNotNull($byNull);
            self::assertNotNull($byEmpty);
            self::assertNull($byEmpty->locale);
            self::assertSame($byNull->getVersionHash(), $byEmpty->getVersionHash());

            try {
                $jsonStorage->hasCode('CON');
                self::fail('Expected InvalidArgumentException for reserved Windows device name');
            } catch (\InvalidArgumentException) {
                // Expected
            }
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function testRound31HyphenatedExtraFieldsConfigSuspiciousHostRouteParamsAndLocaleTrim(): void
    {
        // 1. Symfony Configuration preserves hyphenated keys in extra_fields and extra_fields.*.options
        $processor = new Processor();
        $processed = $processor->processConfiguration(new Configuration(), [[
            'extra_fields' => [
                'hero-style' => [
                    'label' => 'Hero Style',
                    'type' => 'select',
                    'options' => [
                        'full-width' => 'Full Width',
                        'two-col' => 'Two Columns',
                    ],
                ],
            ],
        ]]);
        self::assertIsArray($processed['extra_fields']);
        self::assertArrayHasKey('hero-style', $processed['extra_fields']);
        self::assertArrayNotHasKey('hero_style', $processed['extra_fields']);
        /** @var array<string, mixed> $heroStyleCfg */
        $heroStyleCfg = $processed['extra_fields']['hero-style'];
        self::assertIsArray($heroStyleCfg['options']);
        self::assertArrayHasKey('full-width', $heroStyleCfg['options']);
        self::assertArrayHasKey('two-col', $heroStyleCfg['options']);

        /** @var array<string, array<string, mixed>> $extraFieldDefs */
        $extraFieldDefs = $processed['extra_fields'];
        $validator = new TreeValidator(extraFields: $extraFieldDefs);
        $validator->validate([
            new MenuItemNode('h1', 'custom', 'Hero', '/hero', extra: ['hero-style' => 'full-width']),
        ]);

        // 2. MenuBuilderExtension handles SuspiciousOperationException on malformed Host headers gracefully
        $storage = new InMemoryMenuStorage();
        $serializer = new TreeSerializer();
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker());
        $manager->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode('home', 'custom', 'Home', '/about'),
        ]));

        $badRequest = Request::create('/about', 'GET', [], [], [], ['HTTP_HOST' => 'bad@host']);
        $requestStack = new RequestStack();
        $requestStack->push($badRequest);

        $ext = new MenuBuilderExtension($manager, $requestStack);
        $node = new MenuItemNode('home', 'custom', 'Home', '/about');
        self::assertFalse($ext->isNodeActive($node));
        // On a subsequent call to the same invalid-host request, Symfony returns '' from getHost();
        // renderBreadcrumbJsonLd() must never emit broken "http:///about" origins.
        $jsonLd = $ext->renderBreadcrumbJsonLd('main');
        self::assertStringNotContainsString('http:///', $jsonLd);
        self::assertStringContainsString('"item":"/about"', $jsonLd);

        // 3. SourceEntityUrlResolver defers app_route with routeParams to RouteUrlResolver (only when route === entityId & eligible)
        $routeCtx = new \Symfony\Component\Routing\RequestContext();
        $routeCollection = new RouteCollection();
        $routeCollection->add('app_about', new Route('/about'));
        $routeCollection->add('admin_secret', new Route('/admin/secret'));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($routeCtx);
        $router->method('getRouteCollection')->willReturn($routeCollection);
        $router->method('generate')->willReturnCallback(
            static function (string $name, array $params = []): string {
                $base = $name === 'admin_secret' ? '/admin/secret' : '/about';

                return $params !== [] ? $base . '?' . http_build_query($params) : $base;
            },
        );
        $routeSource = new RouteMenuSource($router);
        $registry = new MenuSourceRegistry([$routeSource]);
        $chain = new ChainUrlResolver([
            new SourceEntityUrlResolver($registry),
            new RouteUrlResolver($router),
        ]);

        $withParams = new MenuItemNode('r1', RouteMenuSource::KEY, 'Team', '', entityId: 'app_about', route: 'app_about', routeParams: ['tab' => 'team']);
        self::assertSame('/about?tab=team', $chain->resolve($withParams));

        $forgedRoute = new MenuItemNode('r2', RouteMenuSource::KEY, 'Forged', '', entityId: 'app_about', route: 'admin_secret', routeParams: ['x' => '1']);
        self::assertSame('/about', $chain->resolve($forgedRoute));

        $excludedRoute = new MenuItemNode('r3', RouteMenuSource::KEY, 'Excluded', '', entityId: 'admin_secret', route: 'admin_secret', routeParams: ['x' => '1']);
        self::assertSame(SourceEntityUrlResolver::UNRESOLVED_SENTINEL, $chain->resolve($excludedRoute));

        // 4. MenuManager::normalizeLocale() trims whitespace before validation
        $savedLocaleMenu = $manager->saveRawTree('main', [['id' => 'loc1', 'type' => 'custom', 'label' => 'EN', 'url' => '/en']], locale: ' en ');
        self::assertSame('en', $savedLocaleMenu->locale);
        self::assertNotNull($manager->getMenu('main', ' en '));

        $savedBlankLocale = $manager->saveRawTree('main', [['id' => 'loc2', 'type' => 'custom', 'label' => 'Default', 'url' => '/']], locale: '   ');
        self::assertNull($savedBlankLocale->locale);
    }

    public function testRound32RequestContextCacheIsolationDbalCaseExactPortMatchingAndRevisionAttribution(): void
    {
        // 1. RequestContext cache isolation prevents /index.php front-controller poisoning and separates hosts
        $routeCtx = new \Symfony\Component\Routing\RequestContext('/index.php', 'GET', 'example.com', 'https', 80, 443);
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($routeCtx);
        $router->method('generate')->willReturnCallback(
            static function (string $name) use ($routeCtx): string {
                return $routeCtx->getBaseUrl() . '/' . $routeCtx->getHost() . '/' . $name;
            },
        );

        $storage = new InMemoryMenuStorage();
        $serializer = new TreeSerializer();
        $cache = new ArrayAdapter();
        $chain = new ChainUrlResolver([new RouteUrlResolver($router)]);
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, $chain, new MenuSecurityChecker(), cache: $cache, cacheTtl: 3600);
        $manager->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode('c1', 'custom', 'Contact', '', route: 'app_contact'),
        ]));

        // /index.php request resolves its own URL without writing to shared PSR-6 cache
        $frontCtrlItems = $manager->getRenderableItems('main');
        self::assertSame('/index.php/example.com/app_contact', $frontCtrlItems[0]->url);

        // Normal request must NOT be poisoned with /index.php
        $routeCtx->setBaseUrl('');
        $normalItems = $manager->getRenderableItems('main');
        self::assertSame('/example.com/app_contact', $normalItems[0]->url);

        // Second host gets its own isolated cache key
        $routeCtx->setHost('shop.example.com');
        $shopItems = $manager->getRenderableItems('main');
        self::assertSame('/shop.example.com/app_contact', $shopItems[0]->url);

        // 2. DoctrineDbalMenuStorage enforces case-exact identity and avoids fetching metadata blobs when unneeded
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbalStorage = new DoctrineDbalMenuStorage($conn, $serializer, 'lmb_r32_');
        $dbalStorage->save(new MenuDefinition('main', 'Main', [new MenuItemNode('i1', 'custom', 'Home', '/')], locale: 'en'));
        self::assertNotNull($dbalStorage->find('main', 'en'));
        self::assertNull($dbalStorage->find('MAIN', 'en'));
        self::assertTrue($dbalStorage->hasCode('main'));
        self::assertFalse($dbalStorage->hasCode('MAIN'));
        self::assertTrue($dbalStorage->hasPublishedMenu('main', 'en'));
        self::assertFalse($dbalStorage->hasPublishedMenu('MAIN', 'en'));
        $summaries = $dbalStorage->listSummaries();
        self::assertCount(1, $summaries);
        self::assertFalse($summaries[0]['hasDraft']);
        self::assertSame(1, $summaries[0]['itemCount']);

        // 3. MenuBuilderExtension::matchesRequest() checks scheme and port on absolute URLs
        $reqStack = new RequestStack();
        $reqStack->push(Request::create('http://localhost:8000/dashboard'));
        $ext = new MenuBuilderExtension($manager, $reqStack);
        self::assertTrue($ext->isNodeActive(new MenuItemNode('p1', 'custom', 'Same Port', 'http://localhost:8000/dashboard')));
        self::assertFalse($ext->isNodeActive(new MenuItemNode('p2', 'custom', 'Other Port', 'http://localhost:9000/dashboard')));
        self::assertFalse($ext->isNodeActive(new MenuItemNode('p3', 'custom', 'HTTPS', 'https://localhost:8000/dashboard')));

        // 4. appendRevisionSnapshot() does NOT attribute authorless previous snapshots to the next editor
        $revManager = new MenuManager(new InMemoryMenuStorage(), new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker());
        $revManager->save(new MenuDefinition('audit', 'Audit', [new MenuItemNode('v1', 'custom', 'V1', '/v1')]));
        $revManager->saveRawTree('audit', [['id' => 'v2', 'type' => 'custom', 'label' => 'V2', 'url' => '/v2']], savedBy: 'alice');
        $revisions = $revManager->getRevisions('audit');
        self::assertCount(1, $revisions);
        self::assertNull($revisions[0]['savedBy'], 'Authorless previous snapshot must stay null instead of being attributed to the next editor');

        // 5. invalidateCache() trims whitespace-padded locale instead of throwing
        $manager->invalidateCache('main', ' en ');

        // 6. JsonFileMenuStorage::matchesIdentity() rejects locale-less file for localized lookup
        $tmpDir = sys_get_temp_dir() . '/lmb_r32_json_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        try {
            file_put_contents($tmpDir . '/main.en.json', json_encode(['code' => 'main', 'name' => 'Main', 'items' => []], \JSON_THROW_ON_ERROR));
            $jsonStorage = new JsonFileMenuStorage($tmpDir, $serializer);
            self::assertNull($jsonStorage->find('main', 'en'), 'A JSON file omitting locale must not match a localized lookup');
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        // 7. MenuBuilderComponent clamps maxDepth in availableMenus to configured ceiling
        $compStorage = new InMemoryMenuStorage();
        $compManager = new MenuManager($compStorage, new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker());
        $compManager->save(new MenuDefinition('deep', 'Deep', [], maxDepth: 8));
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(true);
        $component = new MenuBuilderComponent(
            menuManager: $compManager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: $serializer,
            urlGenerator: $router,
            defaultMaxDepth: 3,
            securityChecker: new MenuSecurityChecker($authChecker),
        );
        $avail = $component->getAvailableMenus();
        self::assertCount(1, $avail);
        self::assertSame(3, $avail[0]['maxDepth']);
    }

    public function testRound33RequestContextParamsCacheIsolationLocaleSwitcherMemoDbalDeleteByIdAndComponentAuth(): void
    {
        // 1. RouteUrlResolver::getCacheContextState() isolates RequestContext parameters (_locale, tenant, Stringable)
        $routeCtx = new \Symfony\Component\Routing\RequestContext('', 'GET', 'example.com', 'https', 80, 443);
        $routeCtx->setParameter('_locale', 'fr');
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($routeCtx);
        $router->method('generate')->willReturnCallback(
            static function (string $name) use ($routeCtx): string {
                $loc = $routeCtx->getParameter('_locale');
                $locStr = is_scalar($loc) || $loc instanceof \Stringable ? (string) $loc : 'en';

                return '/' . $locStr . '/' . $name;
            },
        );

        $storage = new InMemoryMenuStorage();
        $serializer = new TreeSerializer();
        $cache = new ArrayAdapter();
        $chain = new ChainUrlResolver([new RouteUrlResolver($router)]);
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, $chain, new MenuSecurityChecker(), cache: $cache, cacheTtl: 3600);
        $manager->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode('c1', 'custom', 'Contact', '', route: 'contact'),
        ]));

        self::assertSame('/fr/contact', $manager->getRenderableItems('main', null)[0]->url);
        $routeCtx->setParameter('_locale', 'en');
        self::assertSame('/en/contact', $manager->getRenderableItems('main', null)[0]->url);

        // Stringable parameter objects must remain isolated in memory and bypass shared PSR-6 cache
        $stringableA = new class implements \Stringable {
            public function __toString(): string
            {
                return 'tenant-a';
            }
        };
        $stringableB = new class implements \Stringable {
            public function __toString(): string
            {
                return 'tenant-b';
            }
        };
        $routeCtx->setParameter('_locale', $stringableA);
        self::assertFalse($chain->getCacheContextState()['cacheable']);
        self::assertSame('/tenant-a/contact', $manager->getRenderableItems('main', null)[0]->url);
        $routeCtx->setParameter('_locale', $stringableB);
        self::assertSame('/tenant-b/contact', $manager->getRenderableItems('main', null)[0]->url);

        // 2. MenuBuilderExtension::getMenuItems() reacts to mid-request Request::setLocale() mutations (LocaleSwitcher)
        $routeCtx->setParameter('_locale', 'en');
        $req = Request::create('/en/contact');
        $req->setLocale('en');
        $reqStack = new RequestStack();
        $reqStack->push($req);
        $exprManager = new MenuManager(
            $storage,
            new TreeValidator(),
            $serializer,
            $chain,
            new MenuSecurityChecker(expressionEvaluator: new MenuExpressionEvaluator(requestStack: $reqStack)),
        );
        $exprManager->save(new MenuDefinition('promo', 'Promo', [
            new MenuItemNode('en_only', 'custom', 'English Only', '/en', visibilityExpression: "locale == 'en'"),
        ]));
        $ext = new MenuBuilderExtension($exprManager, $reqStack);
        self::assertCount(1, $ext->getMenuItems('promo', null, false));
        $req->setLocale('tr');
        self::assertCount(0, $ext->getMenuItems('promo', null, false), 'getMenuItems must invalidate per-request memo when Request::setLocale() changes');

        // 3. DoctrineDbalMenuStorage::delete() deletes strictly by exact-case primary key id
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbalStorage = new DoctrineDbalMenuStorage($conn, $serializer, 'lmb_r33_');
        $dbalStorage->save(new MenuDefinition('main', 'Main', [new MenuItemNode('i1', 'custom', 'Home', '/')], locale: 'en'));
        $dbalStorage->delete('MAIN', 'en');
        self::assertNotNull($dbalStorage->find('main', 'en'));
        $dbalStorage->delete('main', 'en');
        self::assertNull($dbalStorage->find('main', 'en'));

        // 4. JsonFileMenuStorage::delete() refuses to unlink a different-case corrupt/unreadable file on disk
        $tmpDir = sys_get_temp_dir() . '/lmb_r33_json_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        try {
            file_put_contents($tmpDir . '/MAIN.json', '{corrupt json');
            $jsonStorage = new JsonFileMenuStorage($tmpDir, $serializer);
            $jsonStorage->delete('main');
            self::assertFileExists($tmpDir . '/MAIN.json', 'Case-insensitive delete must not unlink a different-case unreadable file');
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }

        // 5. MenuBuilderComponent::getLocaleSummaries() requires edit permission (fail-closed)
        $deniedComponent = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            serializer: $serializer,
            urlGenerator: $router,
            configuredLocales: ['en', 'tr'],
            securityChecker: new MenuSecurityChecker(),
        );
        self::assertSame([], $deniedComponent->getLocaleSummaries(new MenuDefinition('main', 'Main', [])));
    }

    public function testRound34ContextParamCollisionGuardsExpressionSuspiciousHostAndJsonCaseCollision(): void
    {
        // 1. RouteUrlResolver::getCacheContextState() prevents delimiter, scalar-type, and control-char/int-key collisions
        $routeCtx = new \Symfony\Component\Routing\RequestContext('', 'GET', 'example.com', 'https', 80, 443);
        $router = $this->createStub(RouterInterface::class);
        $router->method('getContext')->willReturn($routeCtx);
        $resolver = new RouteUrlResolver($router);

        $routeCtx->setParameters(['a=b' => 'c']);
        $stateEq1 = $resolver->getCacheContextState();
        $routeCtx->setParameters(['a' => 'b=c']);
        $stateEq2 = $resolver->getCacheContextState();
        self::assertTrue($stateEq1['cacheable']);
        self::assertTrue($stateEq2['cacheable']);
        self::assertNotSame($stateEq1['key'], $stateEq2['key'], 'Delimiter "=" in keys/values must not collide');

        $typeKeys = [];
        foreach ([null, '', false, 0, '0', true, 1, '1'] as $val) {
            $routeCtx->setParameters(['k' => $val]);
            $st = $resolver->getCacheContextState();
            self::assertTrue($st['cacheable']);
            $typeKeys[] = $st['key'];
        }
        self::assertCount(8, array_unique($typeKeys), 'Distinct scalar/null types in RequestContext must produce distinct cache keys');

        $routeCtx->setParameters([]);
        $emptyState = $resolver->getCacheContextState();
        $routeCtx->setParameters(['tenant' => "acme\n1"]);
        $ctrlState1 = $resolver->getCacheContextState();
        $routeCtx->setParameters(['tenant' => "beta\n2"]);
        $ctrlState2 = $resolver->getCacheContextState();
        $routeCtx->setParameters(['0' => 'a']);
        $intKeyState1 = $resolver->getCacheContextState();
        $routeCtx->setParameters(['0' => 'b']);
        $intKeyState2 = $resolver->getCacheContextState();
        self::assertFalse($ctrlState1['cacheable']);
        self::assertFalse($ctrlState2['cacheable']);
        self::assertFalse($intKeyState1['cacheable']);
        self::assertCount(5, array_unique([$emptyState['key'], $ctrlState1['key'], $ctrlState2['key'], $intKeyState1['key'], $intKeyState2['key']]));

        // 2. MenuExpressionEvaluator does not fail closed on unrelated expressions when Host header is suspicious
        $badHostReq = Request::create('/en/home', 'GET', [], [], [], ['HTTP_HOST' => 'bad@host']);
        $badHostReq->setLocale('en');
        $reqStack = new RequestStack();
        $reqStack->push($badHostReq);
        $evaluator = new MenuExpressionEvaluator(requestStack: $reqStack);
        self::assertTrue($evaluator->evaluate("locale == 'en'"));
        self::assertFalse($evaluator->evaluate("host == 'example.com'"));

        // 3. JsonFileMenuStorage::save() & insertIfAbsent() reject case collision even when existing file is corrupt/unreadable
        $tmpDir = sys_get_temp_dir() . '/lmb_r34_json_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        try {
            file_put_contents($tmpDir . '/Main.json', '{corrupt json');
            if (is_file($tmpDir . '/main.json')) {
                // Case-insensitive filesystem (Windows/macOS)
                $jsonStorage = new JsonFileMenuStorage($tmpDir, new TreeSerializer());
                try {
                    $jsonStorage->save(new MenuDefinition('main', 'Main', []));
                    self::fail('Expected InvalidMenuTreeException when overwriting corrupt different-case file');
                } catch (InvalidMenuTreeException) {
                    // Expected
                }
                self::assertSame('{corrupt json', file_get_contents($tmpDir . '/Main.json'));
            }
        } finally {
            foreach (glob($tmpDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function testRound35ThrowingStringableResourceContextFingerprintAndJsonStatcache(): void
    {
        // 1. RouteUrlResolver & RouteMenuSource survive throwing __toString() Stringable objects and distinguish open resources
        $throwingStringable = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('Boom in __toString');
            }
        };

        $resA = fopen('php://memory', 'rb');
        $resB = fopen('php://memory', 'rb');
        self::assertIsResource($resA);
        self::assertIsResource($resB);

        try {
            $routeCtx = new \Symfony\Component\Routing\RequestContext('', 'GET', 'example.com', 'https', 80, 443);
            $routeCollection = new RouteCollection();
            $routeCollection->add('app_home', new Route('/home'));
            $router = $this->createStub(RouterInterface::class);
            $router->method('getContext')->willReturn($routeCtx);
            $router->method('getRouteCollection')->willReturn($routeCollection);
            $router->method('generate')->willReturn('/home');

            $resolver = new RouteUrlResolver($router);
            $routeSource = new RouteMenuSource($router);

            $routeCtx->setParameters(['bad' => $throwingStringable]);
            $stateThrowing = $resolver->getCacheContextState();
            self::assertFalse($stateThrowing['cacheable']);
            self::assertNotSame('', $stateThrowing['key']);
            self::assertNotNull($routeSource->resolveItem('app_home'));

            $routeCtx->setParameters(['stream' => $resA]);
            $stateResA = $resolver->getCacheContextState();
            $routeCtx->setParameters(['stream' => $resB]);
            $stateResB = $resolver->getCacheContextState();
            self::assertFalse($stateResA['cacheable']);
            self::assertFalse($stateResB['cacheable']);
            self::assertNotSame($stateResA['key'], $stateResB['key'], 'Distinct PHP resources must produce distinct cache-context keys');
            self::assertNotNull($routeSource->resolveItem('app_home'));
        } finally {
            fclose($resA);
            fclose($resB);
        }
    }

    public function testRound14Sweep4ConvergenceAssetMapperDbal46RemappedAliasAndStrictTwig(): void
    {
        // 1. SourceEntityUrlResolver resolves remapped canonical-int associative aliases (['42' => Item('page-42')])
        //    while STILL preventing sparse positional arrays from hijacking deleted numeric IDs
        $remapSource = new class implements BatchResolvableMenuSourceInterface {
            public function getKey(): string
            {
                return 'legacy';
            }

            public function getLabel(): string
            {
                return 'Legacy';
            }

            public function getBadgeColor(): string
            {
                return '#000';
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
                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                return [
                    '42' => new MenuSourceItem('page-42', 'Legacy 42', '/pages/42'),
                ];
            }
        };
        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$remapSource]));
        $legacyNode = new MenuItemNode('l1', 'legacy', 'Old', '', entityId: '42');
        $resolver->warmUpForTree([$legacyNode]);
        self::assertSame('/pages/42', $resolver->resolve($legacyNode));

        // 2. DoctrineDbalMenuStorage::ensureSchema() uses DBAL 4.3+/4.5+ TableEditor cleanly without deprecations
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $dbal = new DoctrineDbalMenuStorage($conn, new TreeSerializer());
        $dbal->save(new MenuDefinition('dbal46', 'DBAL 4.6 Clean', [new MenuItemNode('n1', 'custom', 'Home', '/')]));
        $loaded = $dbal->find('dbal46');
        self::assertNotNull($loaded);
        self::assertSame('DBAL 4.6 Clean', $loaded->name);

        // 3. MenuBuilderBundle::prependExtension() skips framework.asset_mapper on Symfony 8.2+ when asset_mapper extension is absent
        $bundle = new MenuBuilderBundle();
        $containerBuilder = new ContainerBuilder();
        $fileLocator = new FileLocator(\dirname(__DIR__, 3) . '/config');
        $phpLoader = new PhpFileLoader($containerBuilder, $fileLocator);
        $instanceof = [];
        $configurator = new ContainerConfigurator($containerBuilder, $phpLoader, $instanceof, '', 'test');
        $bundle->prependExtension($configurator, $containerBuilder);
        self::assertSame([], $containerBuilder->getExtensionConfig('framework'));
        self::assertSame([], $containerBuilder->getExtensionConfig('asset_mapper'));

        // 4. templates/profiler/liveux_hub.html.twig renders cleanly under Twig strict_variables: true without token
        $hubFsLoader = new FilesystemLoader();
        $hubFsLoader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $hubStubLoader = new \Twig\Loader\ArrayLoader([
            '@WebProfiler/Profiler/layout.html.twig' => '{% block toolbar %}{% endblock %}{% block menu %}{% endblock %}{% block panel %}{% endblock %}',
            '@WebProfiler/Profiler/toolbar_item.html.twig' => '<div class="sf-toolbar-block">{{ icon|raw }}{{ text|raw }}</div>',
        ]);
        $hubTwig = new Environment(new \Twig\Loader\ChainLoader([$hubStubLoader, $hubFsLoader]), ['strict_variables' => true]);
        $hubTwig->addFunction(new \Twig\TwigFunction('url', static fn (string $route, array $params = []): string => '/' . $route));
        $hubCollector = new LiveUXHubDataCollector([
            ['id' => 'liveux_menu_builder', 'label' => 'MenuBuilder', 'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig', 'priority' => 20],
        ]);
        $hubTemplate = $hubTwig->load('@LiveUXMenuBuilder/profiler/liveux_hub.html.twig');
        $renderedToolbar = $hubTemplate->renderBlock('toolbar', [
            'collector' => $hubCollector,
            'profiler_url' => '/_profiler/abc123',
            'profile' => null,
        ]);
        self::assertStringContainsString('LiveUX', $renderedToolbar);
    }

    public function testRound34Sweep5RouteParamsCacheHasMenuFastPathFractionalDatesMergeAliasAndCollationCaseSafety(): void
    {
        // 1. RouteUrlResolver::getCacheContextState() includes RequestContext parameters and rejects non-scalar/control-char params
        $context = new \Symfony\Component\Routing\RequestContext('/app', 'GET', 'example.com', 'https', 80, 443);
        $context->setParameters(['_locale' => 'tr', 'tenant' => 'acme']);
        $router = new class($context) implements RouterInterface {
            public function __construct(private \Symfony\Component\Routing\RequestContext $context)
            {
            }

            public function setContext(\Symfony\Component\Routing\RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): \Symfony\Component\Routing\RequestContext
            {
                return $this->context;
            }

            public function getRouteCollection(): RouteCollection
            {
                return new RouteCollection();
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                $loc = $this->context->getParameter('_locale');

                return '/' . (is_string($loc) && $loc !== '' ? $loc : 'en') . '/' . $name;
            }

            /**
             * @return array<string, mixed>
             */
            public function match(string $pathinfo): array
            {
                return [];
            }
        };
        $routeResolver = new RouteUrlResolver($router);
        $stateTr = $routeResolver->getCacheContextState();
        self::assertTrue($stateTr['cacheable']);

        $context->setParameters(['_locale' => 'en', 'tenant' => 'acme']);
        $stateEn = $routeResolver->getCacheContextState();
        self::assertTrue($stateEn['cacheable']);
        self::assertNotSame($stateTr['key'], $stateEn['key']);

        $context->setParameters(['_locale' => "tr\n"]);
        self::assertFalse($routeResolver->getCacheContextState()['cacheable']);

        $context->setParameters(['obj' => new \stdClass()]);
        self::assertFalse($routeResolver->getCacheContextState()['cacheable']);

        $context->setParameters(['_locale' => 'tr']);

        // 2. TreeValidator accepts fractional-second ISO-8601 schedule dates (JS/PHP parity)
        $validator = new TreeValidator();
        $schedNode = new MenuItemNode(
            id: 'sched1',
            type: 'custom',
            label: 'Promo',
            url: '/promo',
            visibleFrom: '2026-06-01T00:00:00.123Z',
            visibleUntil: '2026-06-02 12:30:45.123456+03:00',
        );
        $validator->validate([$schedNode]);

        // 3. SourceEntityUrlResolver resolves integer-keyed merge alias [10 => Item('20'), 20 => Item('20')] in same menu
        $mergeSource = new class implements BatchResolvableMenuSourceInterface {
            public function getKey(): string
            {
                return 'article';
            }

            public function getLabel(): string
            {
                return 'Articles';
            }

            public function getIcon(): string
            {
                return 'file';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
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
                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                return [
                    10 => new MenuSourceItem('20', 'Canonical 20', '/articles/20'),
                    20 => new MenuSourceItem('20', 'Canonical 20', '/articles/20'),
                ];
            }
        };
        $sourceResolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$mergeSource]));
        $aliasNode = new MenuItemNode('a1', 'article', 'Old 10', '', entityId: '10');
        $canonNode = new MenuItemNode('a2', 'article', 'Canon 20', '', entityId: '20');
        $sourceResolver->warmUpForTree([$aliasNode, $canonNode]);
        self::assertSame('/articles/20', $sourceResolver->resolve($aliasNode));
        self::assertSame('/articles/20', $sourceResolver->resolve($canonNode));

        // 4. MenuManager::hasMenu() hits resolvedTreeMemoryCache after getRenderableItems() with RouteUrlResolver active
        $innerStorage = new InMemoryMenuStorage();
        $countingStorage = new class($innerStorage) implements \LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface {
            public int $findCalls = 0;

            public function __construct(private readonly InMemoryMenuStorage $inner)
            {
            }

            public function find(string $code, ?string $locale = null): ?MenuDefinition
            {
                ++$this->findCalls;

                return $this->inner->find($code, $locale);
            }

            public function findAll(?string $locale = null): array
            {
                return $this->inner->findAll($locale);
            }

            public function save(MenuDefinition $menu): void
            {
                $this->inner->save($menu);
            }

            public function delete(string $code, ?string $locale = null): void
            {
                $this->inner->delete($code, $locale);
            }
        };
        $countingStorage->save(new MenuDefinition('nav', 'Nav', [
            new MenuItemNode('r1', 'route', 'Home', '', route: 'app_home'),
        ]));
        $chainResolver = new ChainUrlResolver([$routeResolver]);
        $mgr = new MenuManager(
            storage: $countingStorage,
            validator: $validator,
            serializer: new TreeSerializer(),
            urlResolver: $chainResolver,
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $rendered = $mgr->getRenderableItems('nav');
        self::assertCount(1, $rendered);
        self::assertSame('/tr/app_home', $rendered[0]->url);
        $callsAfterRender = $countingStorage->findCalls;
        self::assertTrue($mgr->hasMenu('nav'));
        self::assertSame($callsAfterRender, $countingStorage->findCalls, 'hasMenu() must hit resolvedTreeMemoryCache without extra storage lookup');

        // 5. DoctrineDbalMenuStorage enforces strict case sensitivity even on COLLATE NOCASE tables
        $ciConn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $ciConn->executeStatement(
            'CREATE TABLE liveux_menu_ci_menus ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'code VARCHAR(120) COLLATE NOCASE NOT NULL, '
            . 'locale VARCHAR(16) COLLATE NOCASE NOT NULL, '
            . 'name VARCHAR(180) NOT NULL, '
            . 'max_depth INTEGER NOT NULL DEFAULT 4, '
            . 'items_json TEXT NOT NULL, '
            . 'metadata_json TEXT DEFAULT NULL, '
            . 'updated_at VARCHAR(32) NOT NULL'
            . ')'
        );
        $ciStorage = new DoctrineDbalMenuStorage($ciConn, new TreeSerializer(), 'liveux_menu_ci_', false);
        $ciStorage->save(new MenuDefinition('main', 'Main TR', [], 4, 'tr'));

        try {
            $ciStorage->save(new MenuDefinition('Main', 'Collision', [], 4, 'tr'));
            self::fail('Expected InvalidMenuTreeException on case-insensitive code collision.');
        } catch (InvalidMenuTreeException) {
            // Expected
        }

        // Direct rows simulating pre-existing mixed-case rows under a CI collation
        $ciConn->insert('liveux_menu_ci_menus', [
            'code' => 'alpha',
            'locale' => 'tr',
            'name' => 'Alpha lower',
            'max_depth' => 4,
            'items_json' => '[]',
            'metadata_json' => '{}',
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ]);
        $ciConn->insert('liveux_menu_ci_menus', [
            'code' => 'ALPHA',
            'locale' => 'TR',
            'name' => 'Alpha upper',
            'max_depth' => 4,
            'items_json' => '[]',
            'metadata_json' => '{}',
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ]);

        $trOnly = $ciStorage->findAll('tr');
        $trCodes = array_map(static fn (MenuDefinition $m): string => $m->code . ':' . (string) $m->locale, $trOnly);
        self::assertContains('alpha:tr', $trCodes);
        self::assertNotContains('ALPHA:TR', $trCodes);

        self::assertSame(1, $ciStorage->deleteByCode('alpha'));
        self::assertNull($ciStorage->find('alpha', 'tr'));
        self::assertNotNull($ciStorage->find('ALPHA', 'TR'));
    }

    public function testRound35Sweep6UnserializableContextParamsUxIconsLockAndCaseLastSavedByAndEnvPlaceholders(): void
    {
        // 1. RouteUrlResolver & RouteMenuSource must not throw on unserializable array parameters (e.g. Closure in RequestContext)
        $ctx = new \Symfony\Component\Routing\RequestContext('/app', 'GET', 'example.com', 'https', 80, 443);
        $ctx->setParameter('meta', ['cb' => static fn (): int => 1]);
        $routes = new RouteCollection();
        $routes->add('app_home', new Route('/home'));
        $router = new class($ctx, $routes) implements RouterInterface {
            public function __construct(
                private \Symfony\Component\Routing\RequestContext $context,
                private readonly RouteCollection $routes,
            ) {
            }

            public function setContext(\Symfony\Component\Routing\RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): \Symfony\Component\Routing\RequestContext
            {
                return $this->context;
            }

            public function getRouteCollection(): RouteCollection
            {
                return $this->routes;
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/' . $name;
            }

            /**
             * @return array<string, mixed>
             */
            public function match(string $pathinfo): array
            {
                return [];
            }
        };
        $routeUrlResolver = new RouteUrlResolver($router);
        $ctxState = $routeUrlResolver->getCacheContextState();
        self::assertFalse($ctxState['cacheable']);
        self::assertNotSame('', $ctxState['key']);

        $routeSource = new RouteMenuSource($router);
        $searchRes = $routeSource->search('home');
        self::assertCount(1, $searchRes->items);

        // 2. UxIconProvider::isLockAllowed() must respect remoteSearchEnabled: false and support mixed-case local prefixed SVGs
        $tmpIconDir = sys_get_temp_dir() . '/lmb_r35_icons_' . bin2hex(random_bytes(4));
        mkdir($tmpIconDir . '/brand', 0777, true);
        file_put_contents($tmpIconDir . '/brand/My_Logo.svg', '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>');
        try {
            $renderedNames = [];
            $iconRenderer = $this->createStub(IconRendererInterface::class);
            $iconRenderer->method('renderIcon')->willReturnCallback(
                static function (string $name) use (&$renderedNames): string {
                    $renderedNames[] = $name;

                    return '<svg data-name="' . $name . '"></svg>';
                },
            );
            $httpClient = new MockHttpClient([new MockResponse('{}')]);

            $disabledRemoteProvider = new UxIconProvider(
                iconRenderer: $iconRenderer,
                iconDir: $tmpIconDir,
                httpClient: $httpClient,
                cache: new ArrayAdapter(),
                remoteSearchEnabled: false,
                remotePrefixes: ['lucide'],
                allowLock: true,
            );
            self::assertFalse($disabledRemoteProvider->isLockAllowed(), 'isLockAllowed() must be false when iconify_search (remoteSearchEnabled) is disabled');
            $lockResult = $disabledRemoteProvider->lockIcon('lucide:home');
            self::assertFalse($lockResult['locked']);

            self::assertTrue($disabledRemoteProvider->isIconLocked('brand:My_Logo'));
            $svg = $disabledRemoteProvider->render('brand:My_Logo');
            self::assertStringContainsString('data-name="brand:My_Logo"', $svg);
            self::assertSame(['brand:My_Logo'], $renderedNames);

            $finderStorage = new InMemoryMenuStorage();
            $finderStorage->save(new MenuDefinition('icons', 'Icons', [
                new MenuItemNode('n1', 'custom', 'Brand', '/', icon: 'brand:My_Logo'),
            ]));
            $finder = new MenuIconFinder($finderStorage);
            self::assertSame(['brand:My_Logo'], iterator_to_array($finder->icons()));
        } finally {
            @unlink($tmpIconDir . '/brand/My_Logo.svg');
            @rmdir($tmpIconDir . '/brand');
            @rmdir($tmpIconDir);
        }

        // 3. MenuManager::saveRawTree() & updateMenuSettings() clear stale lastSavedBy when actor is null (CLI/anonymous)
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice@example.com', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(true);
        $actorStorage = new InMemoryMenuStorage();
        $actorManager = new MenuManager(
            storage: $actorStorage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker($authChecker, 'ROLE_ADMIN', $tokenStorage),
        );
        $actorManager->saveRawTree('audit', [['id' => 'a1', 'type' => 'custom', 'label' => 'V1', 'url' => '/v1']]);
        self::assertSame('alice@example.com', $actorStorage->find('audit')?->metadata['lastSavedBy'] ?? null);

        // Simulate CLI/anonymous save ($actor === null)
        $tokenStorage->setToken(null);
        $cliManager = new MenuManager(
            storage: $actorStorage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $afterCli = $cliManager->saveRawTree('audit', [['id' => 'a1', 'type' => 'custom', 'label' => 'V2 CLI', 'url' => '/v2']]);
        self::assertArrayNotHasKey('lastSavedBy', $afterCli->metadata, 'CLI/anonymous save must clear stale human lastSavedBy');

        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('bob@example.com', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));
        $actorManager->saveRawTree('audit', [['id' => 'a1', 'type' => 'custom', 'label' => 'V3 Bob', 'url' => '/v3']]);
        $revs = $actorManager->getRevisions('audit');
        self::assertGreaterThanOrEqual(2, count($revs));
        self::assertNull($revs[0]['savedBy'], 'Revision snapshotted from CLI save must not be attributed to previous human editor');
        self::assertSame('alice@example.com', $revs[1]['savedBy']);

        // 4. MenuBuilderBundle::loadExtension() preserves %env(int:...)% and %env(bool:...)% placeholders via real Symfony DI MergeExtensionConfigurationPass
        $paramBag = new \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag([
            'kernel.bundles' => [
                'DoctrineBundle' => 'Doctrine\\Bundle\\DoctrineBundle\\DoctrineBundle',
                'UXIconsBundle' => 'Symfony\\UX\\Icons\\UXIconsBundle',
            ],
            'kernel.project_dir' => sys_get_temp_dir(),
        ]);
        $cb = new ContainerBuilder($paramBag);
        $bundle = new MenuBuilderBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $cb->registerExtension($extension);
        $cb->loadFromExtension('liveux_menu_builder', [
            'max_depth' => '%env(int:MENU_MAX_DEPTH)%',
            'cache_ttl' => '%env(int:MENU_CACHE_TTL)%',
            'allow_menu_management' => '%env(bool:MENU_MANAGE)%',
            'storage' => [
                'driver' => 'doctrine_dbal',
                'auto_create_tables' => '%env(bool:MENU_AUTO_DDL)%',
            ],
            'ux_icons' => [
                'enabled' => true,
                'iconify_search' => '%env(bool:MENU_ICONIFY_SEARCH)%',
            ],
        ]);
        $this->mergeExtensionConfiguration($cb);
        self::assertIsString($cb->getParameter('liveux_menu_builder.max_depth'));
        self::assertStringContainsString('MENU_MAX_DEPTH', $cb->getParameter('liveux_menu_builder.max_depth'));
        self::assertIsString($cb->getParameter('liveux_menu_builder.allow_menu_management'));
        self::assertStringContainsString('MENU_MANAGE', $cb->getParameter('liveux_menu_builder.allow_menu_management'));
        $mgrDef = $cb->getDefinition(MenuManager::class);
        self::assertIsString($mgrDef->getArgument('$cacheTtl'));
        self::assertStringContainsString('MENU_CACHE_TTL', $mgrDef->getArgument('$cacheTtl'));
        $dbalDef = $cb->getDefinition(DoctrineDbalMenuStorage::class);
        self::assertIsString($dbalDef->getArgument('$autoCreateTables'));
        self::assertStringContainsString('MENU_AUTO_DDL', $dbalDef->getArgument('$autoCreateTables'));
        $uxDef = $cb->getDefinition(UxIconProvider::class);
        self::assertIsString($uxDef->getArgument('$remoteSearchEnabled'));
        self::assertStringContainsString('MENU_ICONIFY_SEARCH', $uxDef->getArgument('$remoteSearchEnabled'));
    }

    public function testRound36DbalUpsertTryUpdateIdReplacementAndLockingRead(): void
    {
        $serializer = new TreeSerializer();
        $mysqlPlatform = $this->createStub(\Doctrine\DBAL\Platforms\AbstractMySQLPlatform::class);
        $mysqlPlatform->method('supportsSavepoints')->willReturn(true);

        // Scenario A: Concurrent delete + re-insert replaces id=10 with id=11 between SELECT and UPDATE.
        // Recheck MUST issue SELECT ... FOR UPDATE (locking read) and retry UPDATE on id=11 instead of dropping the write.
        $queriesA = [];
        $updatedIdsA = [];
        $insertCallsA = 0;
        $connA = $this->createStub(Connection::class);
        $connA->method('isTransactionActive')->willReturn(true);
        $connA->method('getDatabasePlatform')->willReturn($mysqlPlatform);
        $connA->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use (&$queriesA): array {
                $queriesA[] = $sql;
                if (count($queriesA) === 1) {
                    return [['id' => 10, 'code' => 'main', 'locale' => '']];
                }

                return [['id' => 11, 'code' => 'main', 'locale' => '']];
            },
        );
        $connA->method('update')->willReturnCallback(
            static function (string $table, array $data, array $criteria) use (&$updatedIdsA): int {
                $id = $criteria['id'] ?? null;
                $updatedIdsA[] = $id;

                return $id === 11 ? 1 : 0;
            },
        );
        $connA->method('insert')->willReturnCallback(
            static function () use (&$insertCallsA): int {
                ++$insertCallsA;

                return 1;
            },
        );

        $storageA = new DoctrineDbalMenuStorage($connA, $serializer, autoCreateTables: false);
        $storageA->save(new MenuDefinition('main', 'Main Menu'));

        self::assertSame([10, 11], $updatedIdsA, 'UPDATE returning 0 must retry UPDATE on replacement primary key id=11');
        self::assertSame(0, $insertCallsA, 'Successful retry UPDATE must not fall through to INSERT');
        self::assertCount(2, $queriesA);
        self::assertStringNotContainsString('FOR UPDATE', $queriesA[0]);
        self::assertStringContainsString('FOR UPDATE', $queriesA[1], '0-row UPDATE re-check inside MySQL transaction must use locking read (FOR UPDATE)');

        // Scenario B: Row concurrently deleted (not re-inserted) before UPDATE; locking re-check returns empty -> falls through to INSERT.
        $queriesB = [];
        $insertCallsB = 0;
        $connB = $this->createStub(Connection::class);
        $connB->method('isTransactionActive')->willReturn(true);
        $connB->method('getDatabasePlatform')->willReturn($mysqlPlatform);
        $connB->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use (&$queriesB): array {
                $queriesB[] = $sql;

                return count($queriesB) === 1 ? [['id' => 20, 'code' => 'main', 'locale' => '']] : [];
            },
        );
        $connB->method('update')->willReturn(0);
        $connB->method('insert')->willReturnCallback(
            static function () use (&$insertCallsB): int {
                ++$insertCallsB;

                return 1;
            },
        );

        $storageB = new DoctrineDbalMenuStorage($connB, $serializer, autoCreateTables: false);
        $storageB->save(new MenuDefinition('main', 'Main Menu'));

        self::assertSame(1, $insertCallsB, 'Deleted row during UPDATE must fall through to INSERT instead of silently dropping write');
        self::assertCount(2, $queriesB);
        self::assertStringContainsString('FOR UPDATE', $queriesB[1]);

        // Scenario C: Unchanged-values MySQL UPDATE returns 0, locking re-check confirms same id=30 -> succeeds without INSERT.
        $insertCallsC = 0;
        $connC = $this->createStub(Connection::class);
        $connC->method('isTransactionActive')->willReturn(true);
        $connC->method('getDatabasePlatform')->willReturn($mysqlPlatform);
        $connC->method('fetchAllAssociative')->willReturn([['id' => 30, 'code' => 'main', 'locale' => '']]);
        $connC->method('update')->willReturn(0);
        $connC->method('insert')->willReturnCallback(
            static function () use (&$insertCallsC): int {
                ++$insertCallsC;

                return 1;
            },
        );

        $storageC = new DoctrineDbalMenuStorage($connC, $serializer, autoCreateTables: false);
        $storageC->save(new MenuDefinition('main', 'Main Menu'));

        self::assertSame(0, $insertCallsC, 'Unchanged row with matching id=30 must not trigger redundant INSERT');
    }

    public function testRound37Sweep7BadgeAlphaContrastEnvPrefixesIconFinderCiHasCodeInsertIfAbsentAndJsonCorruptEmptyCode(): void
    {
        // 1. MenuBuilderExtension::getContrastTextColor() matches JS 0.1791 / #000000 + #RGBA / #RRGGBBAA alpha compositing
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#0ea5e9'));
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#f97316'));
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#fb7185'));
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#00000010'));
        self::assertSame('#000000', MenuBuilderExtension::getContrastTextColor('#0001'));
        self::assertSame('#ffffff', MenuBuilderExtension::getContrastTextColor('#000000ff'));

        // 2. MenuBuilderBundle preserves case-sensitive %env(...)% placeholders in ux_icons.iconify_prefixes
        $paramBag = new \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag([
            'kernel.bundles' => ['UXIconsBundle' => 'Symfony\\UX\\Icons\\UXIconsBundle'],
            'kernel.project_dir' => sys_get_temp_dir(),
        ]);
        $cb = new ContainerBuilder($paramBag);
        $bundle = new MenuBuilderBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $cb->registerExtension($extension);
        $cb->loadFromExtension('liveux_menu_builder', [
            'ux_icons' => [
                'enabled' => true,
                'iconify_prefixes' => ['%env(MENU_ICON_PREFIX)%'],
            ],
        ]);
        $this->mergeExtensionConfiguration($cb);
        $uxDef = $cb->getDefinition(UxIconProvider::class);
        $prefixesArg = $uxDef->getArgument('$remotePrefixes');
        self::assertIsArray($prefixesArg);
        self::assertIsString($prefixesArg[0] ?? null);
        self::assertStringContainsString('MENU_ICON_PREFIX', $prefixesArg[0], 'iconify_prefixes must not lowercase %env(...)% placeholder identifiers');

        // 3. MenuIconFinder normalizes mixed-case remote Iconify names (Lucide:Home -> lucide:home) while preserving exact-case local SVGs
        $tmpIcons = sys_get_temp_dir() . '/lmb_r37_icons_' . bin2hex(random_bytes(4));
        mkdir($tmpIcons . '/brand', 0777, true);
        file_put_contents($tmpIcons . '/brand/MyLogo.svg', '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>');
        try {
            $iconStorage = new InMemoryMenuStorage();
            $iconStorage->save(new MenuDefinition('i', 'Icons', [
                new MenuItemNode('i1', 'custom', 'Remote', '/', icon: 'Lucide:Home'),
                new MenuItemNode('i2', 'custom', 'Local', '/', icon: 'brand:MyLogo'),
                new MenuItemNode('i3', 'custom', 'LocalUnderscore', '/', icon: 'brand:My_Logo'),
            ]));
            $finder = new MenuIconFinder($iconStorage, $tmpIcons);
            $found = iterator_to_array($finder->icons());
            self::assertSame(['lucide:home', 'brand:MyLogo', 'brand:My_Logo'], $found);
        } finally {
            @unlink($tmpIcons . '/brand/MyLogo.svg');
            @rmdir($tmpIcons . '/brand');
            @rmdir($tmpIcons);
        }

        // 4. DoctrineDbalMenuStorage::hasCode() & insertIfAbsent() handle case-insensitive SQL collations accurately
        $ciConn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $ciConn->executeStatement(
            'CREATE TABLE liveux_r37_menus ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'code VARCHAR(120) COLLATE NOCASE NOT NULL, '
            . 'locale VARCHAR(16) COLLATE NOCASE NOT NULL, '
            . 'name VARCHAR(180) NOT NULL, '
            . 'max_depth INTEGER NOT NULL DEFAULT 4, '
            . 'items_json TEXT NOT NULL, '
            . 'metadata_json TEXT DEFAULT NULL, '
            . 'updated_at VARCHAR(32) NOT NULL, '
            . 'UNIQUE(code, locale)'
            . ')'
        );
        $ciStorage = new DoctrineDbalMenuStorage($ciConn, new TreeSerializer(), 'liveux_r37_', false);
        self::assertTrue($ciStorage->insertIfAbsent(new MenuDefinition('main', 'Main EN', [], 4, 'en')));
        self::assertTrue($ciStorage->insertIfAbsent(new MenuDefinition('Main', 'Main TR', [], 4, 'tr')));
        self::assertTrue($ciStorage->hasCode('main'));
        self::assertTrue($ciStorage->hasCode('Main'), 'hasCode() must not collapse different-case codes via SQL DISTINCT under CI collation');

        try {
            $ciStorage->insertIfAbsent(new MenuDefinition('MAIN', 'Collision', [], 4, 'en'));
            self::fail('Expected InvalidMenuTreeException when insertIfAbsent collides with different-case record under CI collation.');
        } catch (InvalidMenuTreeException) {
            // Expected
        }
        self::assertFalse($ciStorage->insertIfAbsent(new MenuDefinition('main', 'Duplicate', [], 4, 'en')));

        // 5. JsonFileMenuStorage::findAll() skips corrupt empty-code JSON files & insertIfAbsent() handles existing corrupt file cleanly
        $tmpJson = sys_get_temp_dir() . '/lmb_r37_json_' . bin2hex(random_bytes(4));
        mkdir($tmpJson, 0777, true);
        try {
            file_put_contents($tmpJson . '/empty_code.json', '{"code":""}');
            file_put_contents($tmpJson . '/broken.json', '{not valid json');
            $jsonStorage = new JsonFileMenuStorage($tmpJson, new TreeSerializer());
            self::assertSame([], $jsonStorage->findAll(), 'findAll() must skip corrupt JSON with empty code');
            self::assertFalse($jsonStorage->insertIfAbsent(new MenuDefinition('broken', 'Broken', [])));
        } finally {
            foreach (glob($tmpJson . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpJson);
        }
    }

    public function testRound38Sweep8UxIconsCaseInsensitiveFsExactCasingAndTwigZeroValues(): void
    {
        // 1. UxIconProvider & MenuIconFinder normalize mixed-case 'Lucide:Home' to 'lucide:home' even when lowercase lucide/home.svg exists on case-insensitive FS (Windows/macOS)
        $tmpIcons = sys_get_temp_dir() . '/lmb_r38_icons_' . bin2hex(random_bytes(4));
        mkdir($tmpIcons . '/lucide', 0777, true);
        file_put_contents($tmpIcons . '/lucide/home.svg', '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>');
        try {
            $renderedNames = [];
            $iconRenderer = $this->createStub(IconRendererInterface::class);
            $iconRenderer->method('renderIcon')->willReturnCallback(
                static function (string $name) use (&$renderedNames): string {
                    $renderedNames[] = $name;

                    return '<svg data-icon="' . $name . '"></svg>';
                },
            );

            $provider = new UxIconProvider(
                iconRenderer: $iconRenderer,
                iconDir: $tmpIcons,
                httpClient: null,
                cache: new ArrayAdapter(),
                remoteSearchEnabled: false,
                remotePrefixes: ['lucide'],
                allowLock: false,
            );
            self::assertTrue($provider->isIconLocked('Lucide:Home'));
            $svg = $provider->render('Lucide:Home');
            self::assertSame('<svg data-icon="lucide:home"></svg>', $svg);
            self::assertSame(['lucide:home'], $renderedNames, 'Locked lowercase lucide/home.svg must render as lucide:home on case-insensitive FS');

            $iconStorage = new InMemoryMenuStorage();
            $iconStorage->save(new MenuDefinition('nav', 'Nav', [
                new MenuItemNode('i1', 'custom', 'Home', '/', icon: 'Lucide:Home'),
            ]));
            $finder = new MenuIconFinder($iconStorage, $tmpIcons);
            self::assertSame(['lucide:home'], iterator_to_array($finder->icons()), 'MenuIconFinder must normalize Lucide:Home to lucide:home when on-disk file is lowercase lucide/home.svg');
        } finally {
            @unlink($tmpIcons . '/lucide/home.svg');
            @rmdir($tmpIcons . '/lucide');
            @rmdir($tmpIcons);
        }

        // 2. Twig _link.html.twig & mega.html.twig preserve valid '0' URL, description, and banner fields under strict_variables: true
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $manager->save(new MenuDefinition('zero_mega', 'Zero Mega', [
            new MenuItemNode(
                id: 'z1',
                type: 'custom',
                label: 'Zero Root',
                url: '0',
                badge: '0',
                extra: [
                    'description' => '0',
                    'bannerTitle' => '0',
                    'bannerText' => '0',
                    'bannerCta' => '0',
                    'bannerUrl' => '0',
                ],
            ),
        ]));
        $ext = new MenuBuilderExtension($manager, new RequestStack());
        $loader = new FilesystemLoader([__DIR__ . '/../../../templates']);
        $loader->addPath(__DIR__ . '/../../../templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension($ext);

        $html = $ext->renderMenu($twig, 'zero_mega', ['preset' => 'mega']);
        self::assertStringContainsString('href="0"', $html, 'Relative URL "0" must not be collapsed to "#"');
        self::assertStringContainsString('<span class="lmb-mega-desc">0</span>', $html, 'Description "0" must render');
        self::assertStringContainsString('aria-label="0"', $html, 'Banner title "0" must be used as aria-label');
        self::assertStringContainsString('<div class="lmb-mega-banner-title">0</div>', $html);
        self::assertStringContainsString('<p class="lmb-mega-banner-text">0</p>', $html);
        self::assertStringContainsString('<a class="lmb-mega-banner-cta" href="0">0</a>', $html);
    }

    public function testRound39DiEnvValidationClampedMaxDepthUrlParityAndUtf8Hash(): void
    {
        // 1. Compile-time *.enabled flags reject runtime %env(bool:...)% placeholders loudly instead of silently coercing to true
        $paramBag = new \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag([
            'kernel.bundles' => ['UXIconsBundle' => 'Symfony\\UX\\Icons\\UXIconsBundle'],
            'kernel.project_dir' => sys_get_temp_dir(),
        ]);
        $cb = new ContainerBuilder($paramBag);
        $bundle = new MenuBuilderBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $cb->registerExtension($extension);
        $cb->loadFromExtension('liveux_menu_builder', [
            'ux_icons' => [
                'enabled' => '%env(bool:MB_UX_ENABLED)%',
            ],
        ]);
        try {
            $this->mergeExtensionConfiguration($cb);
            self::fail('Expected InvalidConfigurationException when compile-time ux_icons.enabled uses %env(bool:...)%.');
        } catch (\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException $e) {
            self::assertStringContainsString('ux_icons.enabled', $e->getMessage());
        }

        // 2. Configuration allows empty placeholder strings (from ValidateEnvPlaceholdersPass) while rejecting invalid literals,
        //    and UxIconProvider / RouteMenuSource enforce runtime validation.
        $processor = new Processor();
        $processedEnvDummy = $processor->processConfiguration(new Configuration(), [[
            'locales' => [''],
            'ux_icons' => ['iconify_prefixes' => ['']],
            'routes_source' => [
                'badge_color' => '',
                'include_patterns' => [''],
                'exclude_patterns' => [''],
            ],
        ]]);
        self::assertSame([''], $processedEnvDummy['locales']);

        try {
            $processor->processConfiguration(new Configuration(), [[
                'ux_icons' => ['iconify_prefixes' => ['bad_prefix']],
            ]]);
            self::fail('Expected invalid iconify prefix literal to fail Configuration validation.');
        } catch (\Symfony\Component\Config\Definition\Exception\InvalidConfigurationException) {
            // Expected
        }

        $iconRenderer = $this->createStub(IconRendererInterface::class);
        $validProvider = new UxIconProvider($iconRenderer, sys_get_temp_dir(), remotePrefixes: ['', 'Lucide']);
        self::assertSame(['lucide'], $validProvider->getRemotePrefixes());
        try {
            new UxIconProvider($iconRenderer, sys_get_temp_dir(), remotePrefixes: ['bad_prefix']);
            self::fail('Expected UxIconProvider to reject invalid non-empty remote prefix at runtime.');
        } catch (\InvalidArgumentException) {
            // Expected
        }

        $emptyRouter = $this->createStub(RouterInterface::class);
        $emptyRouter->method('getRouteCollection')->willReturn(new RouteCollection());
        $routeSource = new RouteMenuSource($emptyRouter, badgeColor: 'not-a-hex', includePatterns: [''], excludePatterns: ['']);
        self::assertSame('#0ea5e9', $routeSource->getBadgeColor());

        // 3. MenuBuilderApiController & ImportMenuCommand clamp out-of-range configuredMaxDepth (e.g. from %env(int:...)%) to 1..10
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager($storage, new TreeValidator(), new TreeSerializer(), new ChainUrlResolver(), new MenuSecurityChecker(null, ''));
        $lowController = new MenuBuilderApiController($manager, new MenuSourceRegistry(), new MenuSecurityChecker(null, ''), configuredMaxDepth: 0);
        $saveRes = $lowController->save(Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'code' => 'clamped_low',
            'items' => [['id' => 'c1', 'type' => 'custom', 'label' => 'Root', 'url' => '/']],
        ], \JSON_THROW_ON_ERROR)));
        self::assertSame(Response::HTTP_OK, $saveRes->getStatusCode(), 'Clamped configuredMaxDepth=0->1 must allow saving root-level items');
        $decodedLow = json_decode((string) $saveRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedLow);
        self::assertIsArray($decodedLow['menu'] ?? null);
        self::assertSame(1, $decodedLow['menu']['maxDepth'] ?? null);

        $highImportFile = sys_get_temp_dir() . '/lmb_r39_import_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($highImportFile, json_encode([
            'code' => 'clamped_high',
            'name' => 'Clamped High',
            'maxDepth' => 99,
            'items' => [['id' => 'h1', 'type' => 'custom', 'label' => 'Root', 'url' => '/']],
        ], \JSON_THROW_ON_ERROR));
        try {
            $importCmd = new ImportMenuCommand($manager, configuredMaxDepth: 25);
            $tester = new CommandTester($importCmd);
            self::assertSame(Command::SUCCESS, $tester->execute(['file' => $highImportFile]));
            self::assertSame(10, $storage->find('clamped_high')?->maxDepth);
        } finally {
            @unlink($highImportFile);
        }

        // 4. TreeValidator::isSafeUrl() matches Twig render regexes on relative backslashes and image query-only URLs
        self::assertFalse(TreeValidator::isSafeUrl('foo\\bar'));
        self::assertTrue(TreeValidator::isSafeUrl('?page=2', allowMailtoTel: true, allowFragmentOnly: true));
        self::assertFalse(TreeValidator::isSafeUrl('?page=2', allowMailtoTel: false, allowFragmentOnly: false));

        // 5. MenuDefinition::getItemsHash() & getVersionHash() never collide on malformed UTF-8 programmatic trees
        $defA = new MenuDefinition('utf8_test', 'Menu', [new MenuItemNode('u1', 'custom', "Bad\xFF A", '/a')]);
        $defB = new MenuDefinition('utf8_test', 'Menu', [new MenuItemNode('u2', 'custom', "Bad\xFF B", '/b')]);
        self::assertNotSame($defA->getItemsHash(), $defB->getItemsHash());
        self::assertNotSame($defA->getVersionHash(), $defB->getVersionHash());
    }

    public function testRound40Sweep9MalformedUtf8QueryRouteAndBoundedLocalesParsing(): void
    {
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $hierSource = new class implements HierarchicalMenuSourceInterface {
            public function getKey(): string
            {
                return 'cat';
            }

            public function getLabel(): string
            {
                return 'Categories';
            }

            public function getIcon(): string
            {
                return 'folder';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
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
                return null;
            }

            public function resolveSubtree(string $entityId, int $maxDepth = 4): array
            {
                return [];
            }
        };
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry([$hierSource]),
            securityChecker: new MenuSecurityChecker(null, ''),
            csrfTokenManager: null,
            configuredMaxDepth: 4,
            iconProvider: null,
            allowMenuManagement: true,
        );

        // 1. Malformed UTF-8 in GET query params returns clean 400 Bad Request instead of uncaught JsonResponse 500
        $badLoadRes = $controller->loadMenu('main', Request::create('/menu/main', 'GET', ['locale' => "\xFF\xFE"]));
        self::assertSame(Response::HTTP_BAD_REQUEST, $badLoadRes->getStatusCode());

        $badRevRes = $controller->revisions('main', Request::create('/revisions/main', 'GET', ['locale' => "\xFF\xFE"]));
        self::assertSame(Response::HTTP_BAD_REQUEST, $badRevRes->getStatusCode());

        // 2. Malformed UTF-8 in resolveSubtree entityId route param returns clean 400 Bad Request
        $badSubtreeRes = $controller->resolveSubtree('cat', "\xFF\xFE", Request::create('/sources/cat/subtree/bad'));
        self::assertSame(Response::HTTP_BAD_REQUEST, $badSubtreeRes->getStatusCode());

        // 3. Huge locales query list is bounded cleanly without unbounded iteration or >16 summaries
        $hugeLocales = implode(',', array_map(static fn (int $i): string => 'l' . $i, range(1, 500)));
        $boundedRes = $controller->loadMenu('main', Request::create('/menu/main', 'GET', ['locales' => $hugeLocales]));
        self::assertSame(Response::HTTP_OK, $boundedRes->getStatusCode());
        $boundedData = json_decode((string) $boundedRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($boundedData);
        self::assertIsArray($boundedData['locales']);
        self::assertCount(16, $boundedData['locales']);
    }

    public function testRound41Sweep10NestedPostFlushSurvivesFlushAndClearAndWeakMapIsolation(): void
    {
        // 1. Bundle registers MenuCacheDoctrineListener without onFlush/onClear tags
        $bundle = new MenuBuilderBundle();
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.bundles', ['DoctrineBundle' => \stdClass::class]);
        $instanceof = [];
        $bundleFile = (new \ReflectionClass(MenuBuilderBundle::class))->getFileName();
        self::assertIsString($bundleFile);
        $loader = new PhpFileLoader($builder, new FileLocator(\dirname($bundleFile)));
        $configurator = new ContainerConfigurator($builder, $loader, $instanceof, $bundleFile, $bundleFile);
        $bundle->loadExtension([
            'storage' => 'memory',
            'cache' => [
                'enabled' => true,
                'pool' => null,
                'ttl' => 3600,
                'invalidate_on_entities' => [],
            ],
            'security' => ['role' => 'ROLE_ADMIN'],
            'builder' => [
                'default_max_depth' => 3,
                'default_locales' => ['en'],
                'default_skin' => 'zinc',
                'allow_menu_management' => true,
            ],
            'icon_provider' => 'auto',
            'ux_icons' => [
                'lock_path' => null,
                'default_prefix' => 'lucide',
                'default_class' => 'lmb-icon',
            ],
            'file_manager' => [
                'enabled' => false,
                'profile' => 'default',
            ],
            'extra_fields' => [],
            'menus' => [],
        ], $configurator, $builder);

        self::assertTrue($builder->hasDefinition(MenuCacheDoctrineListener::class));
        $doctrineTags = $builder->getDefinition(MenuCacheDoctrineListener::class)->getTag('doctrine.event_listener');
        $registeredEvents = array_map(
            static fn (array $attrs): string => is_string($attrs['event'] ?? null) ? $attrs['event'] : '',
            $doctrineTags,
        );
        self::assertSame(['postPersist', 'postUpdate', 'postRemove', 'postFlush'], $registeredEvents);

        // 2. Open EM nested onFlush/onClear during earlier postFlush listeners must NOT wipe queued invalidations
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'Before', url: '/before'),
        ]));
        $cache = new ArrayAdapter();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 3600,
        );
        self::assertSame('Before', $manager->getRenderableItems('main')[0]->label);

        // Mutate underlying storage without calling MenuManager::saveMenu() so cache stays stale until invalidated
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'After', url: '/after'),
        ]));
        self::assertSame('Before', $manager->getRenderableItems('main')[0]->label);

        $openEm = $this->createStub(EntityManagerInterface::class);
        $openEm->method('isOpen')->willReturn(true);

        $listener = new MenuCacheDoctrineListener($manager);
        $listener->postUpdate(new PostUpdateEventArgs(new DummyCachedEntity(), $openEm));
        $listener->onFlush(new OnFlushEventArgs($openEm));
        $listener->onClear(new OnClearEventArgs($openEm));
        $listener->postFlush(new PostFlushEventArgs($openEm));

        self::assertSame('After', $manager->getRenderableItems('main')[0]->label);

        // 3. Closed EM (rolled-back/crashed transaction) drops queued invalidation on onClear/onFlush
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'RolledBack', url: '/rolled-back'),
        ]));
        self::assertSame('After', $manager->getRenderableItems('main')[0]->label);

        $closedEm = $this->createStub(EntityManagerInterface::class);
        $closedEm->method('isOpen')->willReturn(false);

        $listener->postUpdate(new PostUpdateEventArgs(new DummyCachedEntity(), $closedEm));
        $listener->onClear(new OnClearEventArgs($closedEm));
        $listener->postFlush(new PostFlushEventArgs($closedEm));

        self::assertSame('After', $manager->getRenderableItems('main')[0]->label);

        // 4. Separate EntityManagers stay isolated in WeakMap
        $otherEm = $this->createStub(EntityManagerInterface::class);
        $otherEm->method('isOpen')->willReturn(true);
        $listener->postUpdate(new PostUpdateEventArgs(new DummyCachedEntity(), $openEm));
        $listener->postFlush(new PostFlushEventArgs($otherEm));
        self::assertSame('After', $manager->getRenderableItems('main')[0]->label);
        $listener->postFlush(new PostFlushEventArgs($openEm));
        self::assertSame('RolledBack', $manager->getRenderableItems('main')[0]->label);
    }

    public function testRound42Sweep11ClosedEmFlushGuardDotSegmentEntityIdAndUtf8Etag(): void
    {
        // 1. MenuCacheDoctrineListener skips rolled-back/closed EM even when postFlush()/flushPendingInvalidations() runs without onClear()
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'Cached', url: '/cached'),
        ]));
        $cache = new ArrayAdapter();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 3600,
        );
        self::assertSame('Cached', $manager->getRenderableItems('main')[0]->label);

        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'Updated', url: '/updated'),
        ]));
        $emOpen = true;
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('isOpen')->willReturnCallback(static function () use (&$emOpen): bool {
            return $emOpen;
        });

        $listener = new MenuCacheDoctrineListener($manager);
        $listener->postUpdate(new PostUpdateEventArgs(new DummyCachedEntity(), $em));
        $emOpen = false; // Simulate rollback/close inside UnitOfWork::commit()
        $listener->flushPendingInvalidations(null);
        self::assertSame('Cached', $manager->getRenderableItems('main')[0]->label);

        // Also skipped on scoped flushPendingInvalidations($closedEm) and postUpdate on already-closed EM
        $listener->postUpdate(new PostUpdateEventArgs(new DummyCachedEntity(), $em));
        $listener->postFlush(new PostFlushEventArgs($em));
        self::assertSame('Cached', $manager->getRenderableItems('main')[0]->label);

        // 2. Whitespace-padded dot-segment & slash/backslash entityId/parentId are rejected in routes.php & API controller
        $routesSource = file_get_contents(\dirname(__DIR__, 3) . '/config/routes.php');
        self::assertIsString($routesSource);
        self::assertStringContainsString('(?!\\s*[.]{1,2}\\s*\\z)', $routesSource);

        $hierSource = new class implements HierarchicalMenuSourceInterface, DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'cat';
            }

            public function getLabel(): string
            {
                return 'Cat';
            }

            public function getIcon(): string
            {
                return 'folder';
            }

            public function getBadgeColor(): string
            {
                return '#4f46e5';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20, ?string $locale = null): MenuSourceResult
            {
                return new MenuSourceResult([], 0, $page, false);
            }

            public function resolveItem(string $entityId, ?string $locale = null): ?MenuSourceItem
            {
                return null;
            }

            public function resolveSubtree(string $rootEntityId, int $maxDepth = 3): array
            {
                return [];
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return [];
            }
        };
        $api = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry([$hierSource]),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->resolveSubtree('cat', ' .. ', Request::create('/sources/cat/subtree/%20..%20'))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->resolveSubtree('cat', ' . ', Request::create('/sources/cat/subtree/%20.%20'))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->resolveSubtree('cat', 'a/b', Request::create('/sources/cat/subtree/ab'))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->resolveDynamic('cat', Request::create('/sources/cat/dynamic', 'GET', ['parentId' => '..']))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->resolveDynamic('cat', Request::create('/sources/cat/dynamic', 'GET', ['parentId' => 'foo\\bar']))->getStatusCode());
        self::assertSame(Response::HTTP_OK, $api->resolveDynamic('cat', Request::create('/sources/cat/dynamic', 'GET', ['parentId' => 'cat-42']))->getStatusCode());

        // 3. MenuManager::getMenuEtag() tolerates malformed UTF-8 bytes without throwing JsonException
        $storage->save(new MenuDefinition('utf8_menu', 'UTF8', [
            new MenuItemNode(id: 'u1', type: 'custom', label: "Bad\xFF\xFEUtf8", url: '/bad'),
        ]));
        $etag = $manager->getMenuEtag('utf8_menu');
        self::assertMatchesRegularExpression('/^lmb-[0-9a-f]{16}$/', $etag);
    }

    public function testRound43Sweep12NonFiniteFloatsStrictOptionalStringsUrlEntityParityAndIconLength(): void
    {
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'Home', url: '/'),
        ]));
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $api = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: new MenuSecurityChecker(null, ''),
            allowMenuManagement: true,
        );

        // 1. Non-finite JSON floats (1e309 -> INF) are rejected with 422 instead of HTTP 500
        $infReq = Request::create(
            '/save',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"code":"main","items":[{"id":"n1","type":"custom","label":"Home","url":"/","extra":{"w":1e309}}]}',
        );
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $api->save($infReq)->getStatusCode());

        // Direct validator also rejects programmatic NAN/INF in routeParams and extra
        $validator = new TreeValidator();
        $nanCaught = false;
        try {
            $validator->validate([new MenuItemNode(id: 'x1', type: 'custom', label: 'A', url: '/', routeParams: ['p' => \NAN])]);
        } catch (InvalidMenuTreeException) {
            $nanCaught = true;
        }
        self::assertTrue($nanCaught);

        $infExtraCaught = false;
        try {
            $validator->validate([new MenuItemNode(id: 'x2', type: 'custom', label: 'A', url: '/', extra: ['w' => \INF])]);
        } catch (InvalidMenuTreeException) {
            $infExtraCaught = true;
        }
        self::assertTrue($infExtraCaught);

        // 2. Non-string optional JSON fields in POST endpoints & CLI import return 400 / FAILURE instead of coercing to null
        $badLocaleSave = Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"code":"main","locale":["tr"],"items":[]}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->save($badLocaleSave)->getStatusCode());
        $globalMenu = $storage->find('main', null);
        self::assertNotNull($globalMenu);
        self::assertCount(1, $globalMenu->items);

        $badVerSave = Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"code":"main","expectedVersion":12345,"items":[]}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->save($badVerSave)->getStatusCode());

        $badClone = Request::create('/clone', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"fromCode":"main","fromLocale":["en"]}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->cloneMenu($badClone)->getStatusCode());

        $badCreate = Request::create('/menu/create', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"code":"m2","name":"M2","fromCode":123}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->createMenu($badCreate)->getStatusCode());

        $badUpdate = Request::create('/menu/update', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"code":"main","name":"Main","locale":true}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $api->updateMenu($badUpdate)->getStatusCode());

        $tmpImport = tempnam(sys_get_temp_dir(), 'lmb_imp_');
        self::assertIsString($tmpImport);
        try {
            file_put_contents($tmpImport, '{"code":"main","locale":["tr"],"items":[]}');
            $cmdTester = new CommandTester(new ImportMenuCommand($manager));
            self::assertSame(Command::FAILURE, $cmdTester->execute(['file' => $tmpImport]));
        } finally {
            @unlink($tmpImport);
        }

        // 3. TreeValidator::isSafeUrl() rejects entity-encoded mailto/tel and entity-encoded delimiter masks
        self::assertFalse(TreeValidator::isSafeUrl('mailto&colon;a@b'));
        self::assertFalse(TreeValidator::isSafeUrl('tel&colon;123'));
        self::assertFalse(TreeValidator::isSafeUrl('&#35;javascript:1'));
        self::assertFalse(TreeValidator::isSafeUrl('&#47;javascript:1'));
        self::assertTrue(TreeValidator::isSafeUrl('mailto:a@b'));
        self::assertTrue(TreeValidator::isSafeUrl('/products/item:1'));

        // 4. MenuBuilderExtension::renderIcon() supports up to 100-char CSS class icons matching TreeValidator
        $ext = new MenuBuilderExtension($manager, new RequestStack());
        $longCssIcon = 'fa-solid ' . str_repeat('a', 76);
        self::assertStringContainsString('class="' . $longCssIcon . '"', $ext->renderIcon($longCssIcon));
    }

    public function testRound44Sweep13SiblingLocaleInheritanceBreadcrumbSchemaHeadingActiveAndPackaging(): void
    {
        // 1. MenuManager::getOrCreateMenu() inherits display name and maxDepth from existing sibling locale
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $manager->createMenu('corporate_footer', 'Corporate Footer Navigation', 2, 'en');
        $trDraft = $manager->getOrCreateMenu('corporate_footer', null, 4, 'tr');
        self::assertSame('Corporate Footer Navigation', $trDraft->name);
        self::assertSame(2, $trDraft->maxDepth);
        self::assertSame('tr', $trDraft->locale);

        // Global variant is preferred when present
        $manager->createMenu('primary_nav', 'Primary Navigation', 3, null);
        $deDraft = $manager->getOrCreateMenu('primary_nav', null, 5, 'de');
        self::assertSame('Primary Navigation', $deDraft->name);
        self::assertSame(3, $deDraft->maxDepth);

        // 2. BreadcrumbList JSON-LD skips non-final heading / '#' items without navigable URLs
        $manager->saveRawTree('crumb_schema', [
            [
                'id' => 'r1',
                'type' => 'custom',
                'label' => 'Shop',
                'url' => '/shop',
                'children' => [
                    [
                        'id' => 'h1',
                        'type' => 'heading',
                        'label' => 'Categories',
                        'url' => '',
                        'children' => [
                            [
                                'id' => 'p1',
                                'type' => 'custom',
                                'label' => 'Laptops',
                                'url' => '/shop/laptops',
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://example.com/shop/laptops'));
        $ext = new MenuBuilderExtension($manager, $requestStack);
        $jsonLd = $ext->renderBreadcrumbJsonLd('crumb_schema');
        self::assertStringContainsString('"position":1,"name":"Shop","item":"https://example.com/shop"', $jsonLd);
        self::assertStringContainsString('"position":2,"name":"Laptops","item":"https://example.com/shop/laptops"', $jsonLd);
        self::assertStringNotContainsString('"name":"Categories"', $jsonLd);

        // 3. navbar.html.twig and mega.html.twig apply is-active-ancestor on heading wrappers with active descendants
        $twigLoader = new FilesystemLoader();
        $twigLoader->addPath(\dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($twigLoader, ['strict_variables' => true]);
        $twig->addExtension($ext);
        $items = $manager->getRenderableItems('crumb_schema');
        $navbarHtml = $twig->render('@LiveUXMenuBuilder/render/navbar.html.twig', [
            'code' => 'crumb_schema',
            'items' => $items,
            'options' => [],
        ]);
        self::assertMatchesRegularExpression('/class="lmb-nav-heading[^"]*is-active-ancestor/', $navbarHtml);

        $megaHtml = $twig->render('@LiveUXMenuBuilder/render/mega.html.twig', [
            'code' => 'crumb_schema',
            'items' => [
                new MenuItemNode(
                    id: 'm1',
                    type: 'custom',
                    label: 'Shop',
                    url: '/shop',
                    children: [
                        new MenuItemNode(
                            id: 'col1',
                            type: 'custom',
                            label: 'Devices',
                            url: '/shop/devices',
                            children: [
                                new MenuItemNode(
                                    id: 'subh1',
                                    type: 'heading',
                                    label: 'Portable',
                                    url: '',
                                    children: [
                                        new MenuItemNode(id: 'subl1', type: 'custom', label: 'Laptops', url: '/shop/laptops'),
                                    ],
                                ),
                            ],
                        ),
                    ],
                ),
            ],
            'options' => [],
        ]);
        self::assertMatchesRegularExpression('/class="lmb-mega-subheading[^"]*is-active-ancestor/', $megaHtml);

        // 4. Packaging hygiene (.gitattributes) and EN/TR translation parity for new keys
        $rootDir = \dirname(__DIR__, 3);
        $gitattributes = file_get_contents($rootDir . '/.gitattributes');
        self::assertIsString($gitattributes);
        self::assertStringContainsString('/tests export-ignore', $gitattributes);
        self::assertStringContainsString('/docs export-ignore', $gitattributes);
        self::assertStringContainsString('/demo export-ignore', $gitattributes);
        self::assertStringNotContainsString('/src export-ignore', $gitattributes);
        self::assertStringNotContainsString('/assets export-ignore', $gitattributes);

        foreach (['en', 'tr'] as $lang) {
            $yaml = file_get_contents($rootDir . '/translations/LiveUXMenuBuilderBundle.' . $lang . '.yaml');
            self::assertIsString($yaml);
            self::assertStringContainsString('discard_server_draft_confirm:', $yaml);
            self::assertStringContainsString('menu_name_required:', $yaml);
            self::assertStringContainsString('indent:', $yaml);
        }
    }

    public function testRound45SerializerStringBoolsEnvPrefixValidationAndHashThrowOnError(): void
    {
        // 1. TreeSerializer::denormalize() must parse string booleans safely ("false" !== true)
        $serializer = new TreeSerializer();
        $nodes = $serializer->denormalizeItems([
            [
                'id' => 'b1',
                'type' => 'custom',
                'label' => 'Hidden Node',
                'url' => '/hidden',
                'visible' => 'false',
                'hideOnMobile' => 'true',
                'hideOnDesktop' => '0',
                'syncLabel' => 'no',
                'dynamic' => '1',
                'syncBadge' => 'off',
            ],
        ]);
        self::assertCount(1, $nodes);
        self::assertFalse($nodes[0]->visible, 'String "false" must denormalize to boolean false, not true');
        self::assertTrue($nodes[0]->hideOnMobile);
        self::assertFalse($nodes[0]->hideOnDesktop);
        self::assertFalse($nodes[0]->syncLabel);
        self::assertTrue($nodes[0]->dynamic);
        self::assertFalse($nodes[0]->syncBadge);

        // 2. Configuration accepts valid %env(...)% placeholders in ux_icons.iconify_prefixes while rejecting invalid literals
        $processor = new Processor();
        $cfg = $processor->processConfiguration(new Configuration(), [[
            'ux_icons' => [
                'iconify_prefixes' => ['%env(LIVEUX_PREFIX)%', 'lucide'],
            ],
        ]]);
        self::assertSame(['%env(LIVEUX_PREFIX)%', 'lucide'], $cfg['ux_icons']['iconify_prefixes']);

        // 3. MenuDefinition::getItemsHash() and getVersionHash() throw JsonException on non-encodable NAN/INF instead of silent collision
        $nanDef = new MenuDefinition('nan_menu', 'NaN', [
            new MenuItemNode('n1', 'custom', 'Bad', '/', extra: ['weight' => \NAN]),
        ]);
        try {
            $nanDef->getItemsHash();
            self::fail('Expected JsonException when getItemsHash() encounters NAN float.');
        } catch (\JsonException) {
            // Expected
        }
        try {
            $nanDef->getVersionHash();
            self::fail('Expected JsonException when getVersionHash() encounters NAN float.');
        } catch (\JsonException) {
            // Expected
        }

        // 4. MenuBuilderApiController::save() & ImportMenuCommand preserve names containing control characters up to 180 visible chars
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager($storage, new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker(null, ''));
        $api = new MenuBuilderApiController($manager, new MenuSourceRegistry(), new MenuSecurityChecker(null, ''));
        $longNameWithCtrl = str_repeat("\x07", 20) . str_repeat('A', 175);
        $res = $api->save(Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'code' => 'ctrl_name_test',
            'name' => $longNameWithCtrl,
            'items' => [['id' => 'c1', 'type' => 'custom', 'label' => 'Item', 'url' => '/']],
        ], \JSON_THROW_ON_ERROR)));
        self::assertSame(Response::HTTP_OK, $res->getStatusCode());
        self::assertSame(str_repeat('A', 175), $storage->find('ctrl_name_test')?->name);
    }

    public function testRound46SerializerEmptyBoolDefaultUxIconFallbackAndDoctrineListenerTags(): void
    {
        // 1. TreeSerializer::denormalizeItems() must return $default on empty/whitespace strings instead of coercing to false
        $serializer = new TreeSerializer();
        $nodes = $serializer->denormalizeItems([
            ['id' => 'e1', 'type' => 'custom', 'label' => 'Empty Visible', 'url' => '/e1', 'visible' => ''],
            ['id' => 'e2', 'type' => 'custom', 'label' => 'Space Visible', 'url' => '/e2', 'visible' => '   '],
        ]);
        self::assertTrue($nodes[0]->visible, 'Empty string "visible" must fall back to default true');
        self::assertTrue($nodes[1]->visible, 'Whitespace string "visible" must fall back to default true');

        // 2. UxIconProvider falls back to default prefixes when non-empty config resolves to all-empty entries (never widens allowlist to all sets)
        $iconRenderer = $this->createStub(IconRendererInterface::class);
        $provider = new UxIconProvider($iconRenderer, sys_get_temp_dir(), remotePrefixes: ['', '   ']);
        self::assertSame(['lucide', 'tabler', 'heroicons', 'bi'], $provider->getRemotePrefixes());

        // 3. ImportMenuCommand handles RuntimeException cleanly with FAILURE exit code and escaped error output
        $failingStorage = $this->createStub(\LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface::class);
        $failingStorage->method('find')->willReturn(null);
        $failingStorage->method('save')->willThrowException(new \RuntimeException('Disk full <boom>'));
        $failingManager = new MenuManager($failingStorage, new TreeValidator(), $serializer, new ChainUrlResolver(), new MenuSecurityChecker(null, ''));
        $tmpImport = sys_get_temp_dir() . '/lmb_r46_imp_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmpImport, json_encode([
            'code' => 'fail_menu',
            'items' => [['id' => 'f1', 'type' => 'custom', 'label' => 'Item', 'url' => '/']],
        ], \JSON_THROW_ON_ERROR));
        try {
            $tester = new CommandTester(new ImportMenuCommand($failingManager));
            self::assertSame(Command::FAILURE, $tester->execute(['file' => $tmpImport]));
            self::assertStringContainsString('Import failed:', $tester->getDisplay());
        } finally {
            @unlink($tmpImport);
        }

        // 4. MenuBuilderBundle keeps Doctrine listener tags lean (postPersist/postUpdate/postRemove/postFlush only)
        $bundlePhp = file_get_contents(\dirname(__DIR__, 3) . '/src/MenuBuilderBundle.php');
        self::assertIsString($bundlePhp);
        self::assertStringContainsString("['event' => 'postFlush']", $bundlePhp);
        self::assertStringNotContainsString("['event' => 'onFlush']", $bundlePhp);
        self::assertStringNotContainsString("['event' => 'onClear']", $bundlePhp);
    }

    public function testRound47DbalOracleNullLocaleNormalization(): void
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('fetchAssociative')->willReturn([
            'id' => 1,
            'code' => 'global_menu',
            'locale' => null,
            'name' => 'Global Menu',
            'max_depth' => 4,
            'items_json' => '[]',
            'metadata_json' => null,
            'updated_at' => '2026-01-01T00:00:00+00:00',
        ]);
        $conn->method('fetchAllAssociative')->willReturn([
            [
                'id' => 1,
                'code' => 'global_menu',
                'locale' => null,
                'name' => 'Global Menu',
                'max_depth' => 4,
                'items_json' => '[]',
                'metadata_json' => null,
                'updated_at' => '2026-01-01T00:00:00+00:00',
            ],
        ]);
        $storage = new DoctrineDbalMenuStorage($conn, new TreeSerializer(), autoCreateTables: false);
        $found = $storage->find('global_menu', null);
        self::assertNotNull($found, 'Oracle NULL locale row must match global menu lookup (expectedLocale="")');
        self::assertSame('global_menu', $found->code);
        self::assertTrue($storage->hasPublishedMenu('global_menu', null), 'Oracle NULL locale row must satisfy hasPublishedMenu()');
        self::assertCount(1, $storage->findAll(''), 'Oracle NULL locale row must be returned by findAll(\'\')');
        self::assertArrayHasKey('', $storage->findByCodeAndLocales('global_menu', ['']), 'Oracle NULL locale row must be returned by findByCodeAndLocales()');
    }

    public function testRound50DynamicUnresolvedScanCapQueryOnlyActiveLinkAndProfilerHubResilience(): void
    {
        // 1A. Flat dynamic source returning 1,500 unresolved items: scan budget caps work at 1,000 items with ZERO N+1 resolveItem() calls
        $flatBatchCalls = 0;
        $flatBatchIdsCount = 0;
        $flatSingleItemCalls = 0;
        $flatSource = new class($flatBatchCalls, $flatBatchIdsCount, $flatSingleItemCalls) implements MenuSourceInterface, BatchResolvableMenuSourceInterface, DynamicMenuSourceInterface {
            public function __construct(
                private int &$batchCalls,
                private int &$batchIdsCount,
                private int &$singleCalls,
            ) {
            }

            public function getKey(): string
            {
                return 'dyn_flat';
            }

            public function getLabel(): string
            {
                return 'Dynamic Flat';
            }

            public function getBadgeColor(): string
            {
                return '#4f46e5';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                ++$this->singleCalls;

                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                ++$this->batchCalls;
                $this->batchIdsCount += count($entityIds);

                return [];
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                $items = [];
                for ($i = 1; $i <= 1500; ++$i) {
                    $items[] = new MenuItemNode(
                        id: 'df_' . $i,
                        type: 'dyn_flat',
                        label: 'Item ' . $i,
                        url: '',
                        entityId: (string) $i,
                    );
                }

                return $items;
            }
        };

        $registryFlat = new MenuSourceRegistry([$flatSource]);
        $storageFlat = new InMemoryMenuStorage();
        $storageFlat->save(new MenuDefinition('m_flat', 'Flat Dynamic', [
            new MenuItemNode('root_dyn', 'dyn_flat', 'Catalog', '/catalog', dynamic: true),
        ], maxDepth: 4));
        $managerFlat = new MenuManager(
            storage: $storageFlat,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registryFlat)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registryFlat,
        );
        $resolvedFlat = $managerFlat->getRenderableItems('m_flat');
        self::assertCount(1, $resolvedFlat);
        self::assertSame([], $resolvedFlat[0]->children);
        self::assertSame(0, $flatSingleItemCalls, 'Unresolved dynamic items beyond 500 must NEVER fall back to N+1 resolveItem() queries');
        self::assertSame(1, $flatBatchCalls, '1,000 scan-capped items must be batch-warmed in 1 source resolveItems() call');
        self::assertSame(1000, $flatBatchIdsCount);

        // 1B. Nested dynamic source where 80 unresolved parents each carry 25 children (2,080 nodes):
        // pre-order warmup fills its 1,000 budget around parent #38, and warmRemainingLevelSlice batch-warms parents 39..80 with ZERO N+1 calls
        $nestedSingleCalls = 0;
        $nestedBatchCalls = 0;
        $nestedSource = new class($nestedBatchCalls, $nestedSingleCalls) implements MenuSourceInterface, BatchResolvableMenuSourceInterface, DynamicMenuSourceInterface {
            public function __construct(
                private int &$batchCalls,
                private int &$singleCalls,
            ) {
            }

            public function getKey(): string
            {
                return 'dyn_nested';
            }

            public function getLabel(): string
            {
                return 'Dynamic Nested';
            }

            public function getBadgeColor(): string
            {
                return '#0ea5e9';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], $page, $limit, false);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                ++$this->singleCalls;

                return null;
            }

            public function resolveItems(array $entityIds): array
            {
                ++$this->batchCalls;

                return [];
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                $parents = [];
                for ($p = 1; $p <= 80; ++$p) {
                    $children = [];
                    for ($c = 1; $c <= 25; ++$c) {
                        $children[] = new MenuItemNode(
                            id: sprintf('dn_%d_%d', $p, $c),
                            type: 'dyn_nested',
                            label: 'Child',
                            url: '',
                            entityId: sprintf('c_%d_%d', $p, $c),
                        );
                    }
                    $parents[] = new MenuItemNode(
                        id: 'dp_' . $p,
                        type: 'dyn_nested',
                        label: 'Parent ' . $p,
                        url: '',
                        entityId: 'p_' . $p,
                        children: $children,
                    );
                }

                return $parents;
            }
        };

        $registryNested = new MenuSourceRegistry([$nestedSource]);
        $storageNested = new InMemoryMenuStorage();
        $storageNested->save(new MenuDefinition('m_nested', 'Nested Dynamic', [
            new MenuItemNode('root_nested', 'dyn_nested', 'Categories', '/categories', dynamic: true),
        ], maxDepth: 4));
        $managerNested = new MenuManager(
            storage: $storageNested,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registryNested)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registryNested,
        );
        $resolvedNested = $managerNested->getRenderableItems('m_nested');
        self::assertCount(1, $resolvedNested);
        self::assertSame([], $resolvedNested[0]->children);
        self::assertSame(0, $nestedSingleCalls, 'Nested unresolved parents must be batch-warmed by warmRemainingLevelSlice with 0 N+1 resolveItem() calls');
        self::assertSame(2, $nestedBatchCalls, '1 upfront pre-order warmup + 1 warmRemainingLevelSlice batch call');

        // 2. MenuBuilderExtension::isNodeActive() supports query-only relative links (?page=2) & invalidates request snapshot cleanly
        $reqStack = new RequestStack();
        $reqPage2 = Request::create('https://shop.example.com/catalog?page=2&sort=asc');
        $reqStack->push($reqPage2);
        $twigExt = new MenuBuilderExtension($managerFlat, $reqStack);

        $nodeQueryMatch = new MenuItemNode('q1', 'custom', 'Page 2', '?page=2');
        $nodeQueryFragMatch = new MenuItemNode('q2', 'custom', 'Page 2 Results', '?page=2#results');
        $nodeQueryMismatch = new MenuItemNode('q3', 'custom', 'Page 3', '?page=3');
        $nodeBareQuestion = new MenuItemNode('q4', 'custom', 'Bare Question', '?');
        $nodeFastPath = new MenuItemNode('q5', 'custom', 'Catalog', '/catalog');

        self::assertTrue($twigExt->isNodeActive($nodeQueryMatch, false), 'Query-only URL ?page=2 must match /catalog?page=2&sort=asc');
        self::assertTrue($twigExt->isNodeActive($nodeQueryFragMatch, false), 'Query-only URL with fragment ?page=2#results must match');
        self::assertFalse($twigExt->isNodeActive($nodeQueryMismatch, false));
        self::assertFalse($twigExt->isNodeActive($nodeBareQuestion, false));
        self::assertTrue($twigExt->isNodeActive($nodeFastPath, false));

        $reqStack->pop();
        $reqPage1 = Request::create('https://shop.example.com/catalog?page=1');
        $reqStack->push($reqPage1);
        self::assertFalse($twigExt->isNodeActive($nodeQueryMatch, false), 'Request snapshot must refresh when RequestStack switches requests');
        $twigExt->reset();
        self::assertFalse($twigExt->isNodeActive($nodeQueryMatch, false));

        // 3. LiveUXHubDataCollector exception resilience, boolean/gray metric normalization, unserialize() safety, and LiveUXProfilerHubPass merge
        $hub = new LiveUXHubDataCollector([
            ['id' => 'liveux_menu_builder', 'label' => 'MenuBuilder', 'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig', 'priority' => 90],
        ]);

        $throwingCollector = new class {
            /**
             * @return array<string, mixed>
             */
            public function getLiveuxProfilerSummary(): array
            {
                throw new \RuntimeException('Broken sibling collector');
            }
        };
        $errSummary = $hub->summarize($throwingCollector, 'BrokenBundle');
        self::assertSame('BrokenBundle', $errSummary['label']);
        self::assertSame('warning', $errSummary['status']);
        self::assertSame('error', $errSummary['badge']);

        $boolGrayCollector = new class {
            /**
             * @return array<string, mixed>
             */
            public function getLiveuxProfilerSummary(): array
            {
                return [
                    'label' => 'Captcha',
                    'status' => 'success',
                    'metrics' => [
                        ['label' => 'Adaptive', 'value' => false, 'status' => 'gray'],
                        ['label' => 'Strict', 'value' => true, 'status' => 'green'],
                    ],
                ];
            }
        };
        $okSummary = $hub->summarize($boolGrayCollector, 'Captcha');
        self::assertSame('false', $okSummary['metrics'][0]['value']);
        self::assertSame('gray', $okSummary['metrics'][0]['status'] ?? null);
        self::assertSame('true', $okSummary['metrics'][1]['value']);
        self::assertSame('green', $okSummary['metrics'][1]['status'] ?? null);

        $restoredHub = unserialize(serialize($hub));
        self::assertInstanceOf(LiveUXHubDataCollector::class, $restoredHub);
        $restoredHub->reset();
        $restoredHub->collect(Request::create('/'), new Response());
        self::assertSame([], $restoredHub->getPanels());

        // LiveUXProfilerHubPass merges tagged panels into a pre-existing aliased hub definition
        $hubCb = new ContainerBuilder();
        $hubCb->setDefinition('profiler', new Definition(\stdClass::class));
        $existingHubDef = new Definition(LiveUXHubDataCollector::class, [[
            ['id' => 'liveux_captcha', 'label' => 'Captcha', 'template' => '@LiveUXCaptcha/profiler/captcha.html.twig', 'priority' => 80],
        ]]);
        $hubCb->setDefinition('app.custom_liveux_hub', $existingHubDef);
        $hubCb->setAlias(LiveUXProfilerHubPass::HUB_SERVICE_ID, 'app.custom_liveux_hub');

        $menuColDef = new Definition(\stdClass::class);
        $menuColDef->addTag(LiveUXProfilerHubPass::PANEL_TAG, [
            'id' => 'liveux_menu_builder',
            'label' => 'MenuBuilder',
            'template' => '@LiveUXMenuBuilder/profiler/menu_builder.html.twig',
            'priority' => 90,
        ]);
        $hubCb->setDefinition('test.menu_collector', $menuColDef);

        (new LiveUXProfilerHubPass())->process($hubCb);
        $mergedPanels = $hubCb->getDefinition('app.custom_liveux_hub')->getArgument(0);
        self::assertIsArray($mergedPanels);
        self::assertCount(2, $mergedPanels);
        self::assertIsArray($mergedPanels[0]);
        self::assertIsArray($mergedPanels[1]);
        self::assertSame('liveux_menu_builder', $mergedPanels[0]['id'] ?? null);
        self::assertSame('liveux_captcha', $mergedPanels[1]['id'] ?? null);

        $hubTwig = file_get_contents(\dirname(__DIR__, 3) . '/templates/profiler/liveux_hub.html.twig');
        self::assertIsString($hubTwig);
        self::assertStringContainsString('matched_tab is not null ? item.panel.id is same as(matched_tab) : loop.first', $hubTwig);
    }

    private function mergeExtensionConfiguration(ContainerBuilder $cb, string $alias = 'liveux_menu_builder'): void
    {
        foreach ([
            'kernel.environment' => 'test',
            'kernel.debug' => true,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.cache_dir' => sys_get_temp_dir(),
        ] as $param => $value) {
            if (!$cb->hasParameter($param)) {
                $cb->setParameter($param, $value);
            }
        }
        $ref = new \ReflectionClass(\Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass::class);
        $pass = $ref->getConstructor() !== null
            ? $ref->newInstance([$alias])
            : $ref->newInstance();
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass::class, $pass);
        $pass->process($cb);
    }

    private function makeFileManagerProfile(string $name, bool $allowView): ProfileConfig
    {
        return new ProfileConfig(
            name: $name,
            basePath: '/uploads',
            theme: 'light',
            locale: null,
            volumes: ['uploads'],
            driver: 'LocalFileSystem',
            path: '/tmp/uploads',
            urlPrefix: '/uploads',
            private: false,
            driverOptions: [],
            ignoreDotFiles: true,
            excludePatterns: [],
            sortBy: 'name',
            sortDirection: 'asc',
            foldersFirst: true,
            uploadSubfolder: null,
            uploadAllow: [],
            uploadDeny: [],
            uploadMaxSize: '10M',
            overwritePolicy: 'rename',
            chunkUpload: [],
            naming: [],
            imageOptimization: [],
            thumbnail: [],
            trash: [],
            zip: [],
            ui: [],
            permissions: ['view' => $allowView],
            security: ['voter_enabled' => false],
            cache: [],
            metadata: [],
        );
    }

    /**
     * @param array<string, ProfileConfig> $profiles
     */
    private function makeFileManagerConfigProvider(array $profiles, VolumeConfig $volume): ConfigProviderInterface
    {
        return new class($profiles, $volume) implements ConfigProviderInterface {
            /**
             * @param array<string, ProfileConfig> $profiles
             */
            public function __construct(
                private readonly array $profiles,
                private readonly VolumeConfig $volume,
            ) {
            }

            public function hasProfile(string $name): bool
            {
                return isset($this->profiles[$name]);
            }

            public function getProfile(string $name): ProfileConfig
            {
                return $this->profiles[$name];
            }

            public function getProfileNames(): array
            {
                return array_keys($this->profiles);
            }

            public function hasVolume(string $name): bool
            {
                return $name === $this->volume->name;
            }

            public function getVolume(string $name): VolumeConfig
            {
                return $this->volume;
            }

            public function getVolumes(): array
            {
                return [$this->volume->name => $this->volume];
            }
        };
    }
}

#[InvalidatesMenuCache(['main'])]
class DummyCachedEntity
{
}

#[InvalidatesMenuCache(['invalid code!'])]
class DummyInvalidCodeBaseEntity
{
}

class DummyInvalidCodeChildEntity extends DummyInvalidCodeBaseEntity
{
}
