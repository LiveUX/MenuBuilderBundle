<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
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
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\UxIconProvider;
use LiveUX\MenuBuilderBundle\Command\ExportMenuCommand;
use LiveUX\MenuBuilderBundle\Command\ImportMenuCommand;
use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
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
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\Components\MenuBuilderComponent;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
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
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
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
        self::assertSame('#111827', MenuBuilderExtension::getContrastTextColor('#facc15'));
        self::assertSame('#111827', MenuBuilderExtension::getContrastTextColor('#fff'));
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
        self::assertSame('background:#facc15;color:#111827;', $ext->getBadgeStyle(new MenuItemNode(id: 'b1', type: 'custom', label: 'A', badge: 'X', badgeVariant: 'custom', badgeColor: '#facc15')));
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
        self::assertStringContainsString('background:#facc15;color:#111827;', $explicitGlobalHtml);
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
        $processor = new \Symfony\Component\Config\Definition\Processor();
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
