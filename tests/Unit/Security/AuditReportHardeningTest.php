<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Knp\Menu\MenuFactory;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;
use LiveUX\MenuBuilderBundle\Bridge\FileManager\MenuBuilderAssetUsageChecker;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\UxIconProvider;
use LiveUX\MenuBuilderBundle\Command\ExportMenuCommand;
use LiveUX\MenuBuilderBundle\Contract\CacheContextAwareMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\DependencyInjection\Configuration;
use LiveUX\MenuBuilderBundle\EventListener\MenuCacheDoctrineListener;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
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
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\UX\Icons\IconRendererInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AuditReportHardeningTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'liveux_mb_audit_rpt_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testDeepNestedQueryParametersFailClosedInGuardReadRequest(): void
    {
        $storage = new InMemoryMenuStorage();
        $registry = new MenuSourceRegistry();
        $security = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $security,
            sourceRegistry: $registry,
        );
        $controller = new MenuBuilderApiController($manager, $registry, $security);

        // Depth 9 with invalid UTF-8 (%FF) MUST fail closed (400 Bad Request), never bypass at $depth > 8.
        $deepInvalidReq = Request::create('/_liveux/menu-builder/menu/main?q[a][b][c][d][e][f][g][h][i]=%FF', 'GET');
        $resInvalid = $controller->loadMenu('main', $deepInvalidReq);
        self::assertSame(Response::HTTP_BAD_REQUEST, $resInvalid->getStatusCode());

        // Depth 9 even with ASCII payload is rejected as excessive query nesting.
        $deepAsciiReq = Request::create('/_liveux/menu-builder/menu/main?q[a][b][c][d][e][f][g][h][i]=ok', 'GET');
        $resAscii = $controller->loadMenu('main', $deepAsciiReq);
        self::assertSame(Response::HTTP_BAD_REQUEST, $resAscii->getStatusCode());

        // Standard flat query parameters continue to succeed.
        $validReq = Request::create('/_liveux/menu-builder/menu/main?locale=en', 'GET');
        $resValid = $controller->loadMenu('main', $validReq);
        self::assertSame(Response::HTTP_OK, $resValid->getStatusCode());
    }

    public function testTwigTemplateAllowlistBlocksArbitraryTemplatesAndAllowsConfiguredTemplates(): void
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

        $twig = new Environment(new ArrayLoader([
            '@LiveUXMenuBuilder/render/navbar.html.twig' => '<nav>default:{{ items|length }}</nav>',
            'menu/custom_header.html.twig' => '<header>alias:{{ items|length }}</header>',
            'menu/allowed_override.html.twig' => '<div>allowed:{{ items|length }}</div>',
            'admin/secret_debug.html.twig' => '<pre>SECRET</pre>',
        ]));

        $ext = new MenuBuilderExtension(
            menuManager: $manager,
            requestStack: new RequestStack(),
            iconProvider: null,
            customTemplates: ['header_v2' => 'menu/custom_header.html.twig'],
            allowedTemplates: ['menu/allowed_override.html.twig'],
        );

        self::assertSame('<nav>default:1</nav>', $ext->renderMenu($twig, 'main'));
        self::assertSame('<header>alias:1</header>', $ext->renderMenu($twig, 'main', ['preset' => 'header_v2']));
        self::assertSame('<div>allowed:1</div>', $ext->renderMenu($twig, 'main', ['template' => 'menu/allowed_override.html.twig']));
        self::assertSame('<header>alias:1</header>', $ext->renderMenu($twig, 'main', ['template' => 'menu/custom_header.html.twig']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not allowlisted for liveux_menu()');
        $ext->renderMenu($twig, 'main', ['template' => 'admin/secret_debug.html.twig']);
    }

    public function testConfigurationRejectsUnsafeTwigTemplateNames(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'templates' => ['brand_nav' => 'menu/brand_nav.html.twig'],
            'allowed_templates' => ['@App/menu/footer_alt.html.twig'],
        ]]);
        self::assertSame(['brand_nav' => 'menu/brand_nav.html.twig'], $config['templates']);
        self::assertSame(['@App/menu/footer_alt.html.twig'], $config['allowed_templates']);

        $this->expectException(InvalidConfigurationException::class);
        $processor->processConfiguration(new Configuration(), [[
            'allowed_templates' => ['../config/services.yaml'],
        ]]);
    }

    public function testDoctrineOuterTransactionDefersSharedCacheInvalidationUntilCommitAndLogsErrors(): void
    {
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'V1', url: '/v1'),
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

        // Warm shared PSR-6 cache using a second worker's MenuManager sharing the same $cache & $storage.
        $otherWorkerManager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 3600,
        );
        self::assertSame('V1', $manager->getRenderableItems('main')[0]->label);
        self::assertSame('V1', $otherWorkerManager->getRenderableItems('main')[0]->label);

        $inOuterTx = true;
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$inOuterTx): bool {
            return $inOuterTx;
        });

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('isOpen')->willReturn(true);
        $em->method('getConnection')->willReturn($connection);

        $entity = new #[InvalidatesMenuCache(['main'])] class {};
        $listener = new MenuCacheDoctrineListener($manager, []);

        // Inner flush while outer DBAL transaction is still open (uncommitted):
        $listener->postUpdate(new PostUpdateEventArgs($entity, $em));
        $listener->postFlush(new PostFlushEventArgs($em));

        // Simulate another worker reading before outer transaction commits (DB still returns V1):
        // Because shared PSR-6 version token was NOT rotated prematurely, otherWorker does not poison a new version token.
        $otherWorkerManager->reset();
        self::assertSame('V1', $otherWorkerManager->getRenderableItems('main')[0]->label);

        // Now outer DBAL transaction commits and DB has V2:
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'V2-Committed', url: '/v2'),
        ]));
        $inOuterTx = false;
        $listener->flushCommittedInvalidations();

        $otherWorkerManager->reset();
        self::assertSame('V2-Committed', $otherWorkerManager->getRenderableItems('main')[0]->label);

        // Verify rolled-back / closed EM discards deferred invalidations cleanly on onClear:
        $inOuterTx = true;
        $closedOpen = true;
        $rollbackEm = $this->createStub(EntityManagerInterface::class);
        $rollbackEm->method('isOpen')->willReturnCallback(static function () use (&$closedOpen): bool {
            return $closedOpen;
        });
        $rollbackEm->method('getConnection')->willReturn($connection);
        $listener->postUpdate(new PostUpdateEventArgs($entity, $rollbackEm));
        $listener->postFlush(new PostFlushEventArgs($rollbackEm));
        $closedOpen = false;
        $listener->onClear(new OnClearEventArgs($rollbackEm));
        $inOuterTx = false;
        $listener->flushCommittedInvalidations();

        // Verify cache invalidation exceptions are logged via PSR-3 LoggerInterface without throwing:
        $failingCache = new class implements CacheInterface {
            /**
             * @param array<mixed, mixed>|null $metadata
             */
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                throw new \RuntimeException('Redis connection timeout');
            }

            public function delete(string $key): bool
            {
                throw new \RuntimeException('Redis connection timeout');
            }
        };
        $logs = [];
        $logger = new class($logs) extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<string, mixed>}> */
            public array $records;

            /**
             * @param list<array{level: mixed, message: string, context: array<string, mixed>}> $records
             */
            public function __construct(array &$records)
            {
                $this->records = &$records;
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $failingManager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $failingCache,
            cacheTtl: 3600,
        );
        $loggingListener = new MenuCacheDoctrineListener($failingManager, [], $logger);
        $loggingListener->handleEntity($entity);
        self::assertCount(1, $logs);
        self::assertSame('warning', $logs[0]['level']);
        self::assertSame('main', $logs[0]['context']['menu_code'] ?? null);
    }

    public function testDbalZeroPayloadSummariesBulkDeleteLocaleIndexAndLegacyFallback(): void
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalMenuStorage($conn, new TreeSerializer());

        $storage->save(new MenuDefinition(
            code: 'main',
            name: 'Main Menu',
            items: [
                new MenuItemNode(id: 'n1', type: 'custom', label: 'A', url: '/a', children: [
                    new MenuItemNode(id: 'n2', type: 'custom', label: 'B', url: '/b'),
                ]),
            ],
            maxDepth: 4,
            locale: 'en',
            metadata: [
                'revisions' => [
                    ['id' => 'rev_1', 'items' => [['id' => 'old', 'label' => 'Contains "draft" word in history']]],
                ],
            ],
        ));
        $storage->save(new MenuDefinition(
            code: 'main',
            name: 'Ana Menü',
            items: [new MenuItemNode(id: 'n1', type: 'custom', label: 'A', url: '/tr')],
            maxDepth: 4,
            locale: 'tr',
            metadata: [
                'draft' => ['itemCount' => 5, 'items' => []],
                'revisions' => [['id' => 'rev_tr', 'items' => []]],
            ],
        ));
        $storage->save(new MenuDefinition(
            code: 'MAIN',
            name: 'Uppercase Distinct',
            items: [],
            maxDepth: 4,
            locale: 'en',
        ));

        // Verify composite (locale, name) index was created automatically.
        $indexes = $conn->createSchemaManager()->listTableIndexes($storage->tableName());
        self::assertArrayHasKey('idx_liveux_mb_menus_locale_name', $indexes);

        // Verify _summary is never leaked into hydrated MenuDefinition::$metadata.
        $loadedEn = $storage->find('main', 'en');
        self::assertNotNull($loadedEn);
        self::assertArrayNotHasKey('_summary', $loadedEn->metadata);
        self::assertArrayHasKey('revisions', $loadedEn->metadata);

        // Verify findAllForInspection(true) does NOT load metadata_json for 'main/en' even though revisions contain '"draft"'!
        $inspected = $storage->findAllForInspection(true);
        $byKey = [];
        foreach ($inspected as $m) {
            $byKey[$m->code . ':' . ($m->locale ?? '')] = $m;
        }
        self::assertSame([], $byKey['main:en']->metadata);
        self::assertArrayHasKey('draft', $byKey['main:tr']->metadata);
        self::assertArrayNotHasKey('revisions', $byKey['main:tr']->metadata);

        // Insert a legacy row without _summary directly via SQL and verify listSummaries() handles both fast & legacy rows.
        $conn->insert($storage->tableName(), [
            'code' => 'legacy_nav',
            'locale' => '',
            'name' => 'Legacy Nav',
            'max_depth' => 3,
            'items_json' => json_encode([['id' => 'l1', 'type' => 'custom', 'label' => 'Legacy', 'url' => '/legacy']]),
            'metadata_json' => '{}',
            'updated_at' => '2026-12-29T00:00:00+00:00',
        ]);

        $summaries = $storage->listSummaries();
        $summaryMap = [];
        foreach ($summaries as $s) {
            $summaryMap[$s['code'] . ':' . ($s['locale'] ?? '')] = $s;
        }
        self::assertSame(2, $summaryMap['main:en']['itemCount']);
        self::assertFalse($summaryMap['main:en']['hasDraft']);
        self::assertSame(5, $summaryMap['main:tr']['itemCount']);
        self::assertTrue($summaryMap['main:tr']['hasDraft']);
        self::assertSame(1, $summaryMap['legacy_nav:']['itemCount']);

        // Bulk deleteByCode removes both 'main:en' and 'main:tr' while preserving case-distinct 'MAIN:en'.
        self::assertSame(2, $storage->deleteByCode('main'));
        self::assertNull($storage->find('main', 'en'));
        self::assertNull($storage->find('main', 'tr'));
        self::assertNotNull($storage->find('MAIN', 'en'));
    }

    public function testJsonStorageFastSummaryHeadersAndAtomicExistingFileOverwrites(): void
    {
        $jsonDir = $this->tempDir . \DIRECTORY_SEPARATOR . 'json_menus';
        $storage = new JsonFileMenuStorage($jsonDir, new TreeSerializer());

        // Save and repeatedly overwrite the same file ( including tricky braces/quotes in menu name ).
        for ($i = 1; $i <= 3; ++$i) {
            $items = [];
            for ($k = 1; $k <= $i; ++$k) {
                $items[] = new MenuItemNode(id: 'id_' . $k, type: 'custom', label: 'Item ' . $k, url: '/p' . $k);
            }
            $storage->save(new MenuDefinition(
                code: 'catalog',
                name: 'Catalog {v' . $i . '} "Menu" }',
                items: $items,
                maxDepth: 4,
            ));
        }

        $summaries = $storage->listSummaries();
        self::assertCount(1, $summaries);
        self::assertSame('Catalog {v3} "Menu" }', $summaries[0]['name']);
        self::assertSame(3, $summaries[0]['itemCount']);
        self::assertSame(1, $storage->countAll());

        // Ensure zero leftover .tmp.* files after multiple overwrites.
        $leftoverTemps = glob($jsonDir . \DIRECTORY_SEPARATOR . '*.tmp.*') ?: [];
        self::assertSame([], $leftoverTemps);

        // Also test ExportMenuCommand --force overwriting an existing target file cleanly.
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $exportFile = $this->tempDir . \DIRECTORY_SEPARATOR . 'exported.json';
        file_put_contents($exportFile, '{"old":true}');

        $tester = new CommandTester(new ExportMenuCommand($manager));
        $exitCode = $tester->execute([
            'code' => 'catalog',
            '--output' => $exportFile,
            '--force' => true,
        ]);
        self::assertSame(0, $exitCode);
        $exportedDecoded = json_decode((string) file_get_contents($exportFile), true);
        self::assertIsArray($exportedDecoded);
        self::assertSame('catalog', $exportedDecoded['code'] ?? null);
        self::assertIsArray($exportedDecoded['items'] ?? null);
        self::assertCount(3, $exportedDecoded['items']);
    }

    public function testIconifyNegativeSearchCachingDistinguishesEmptySanitizedResultFromTransportError(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $cache = new ArrayAdapter();
        $httpCalls = 0;

        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$httpCalls): MockResponse {
            ++$httpCalls;
            if (str_contains($url, '/search')) {
                return new MockResponse('{"icons":["lucide:bad-only"],"total":1}', ['http_code' => 200]);
            }

            // Valid HTTP 200 JSON, but icon body contains only disallowed <script> so sanitization yields 0 usable SVGs.
            return new MockResponse('{"prefix":"lucide","icons":{"bad-only":{"body":"<script>alert(1)</script>"}}}', ['http_code' => 200]);
        });

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempDir,
            httpClient: $httpClient,
            cache: $cache,
            remoteSearchEnabled: true,
        );

        $first = $provider->searchRemote('badsvg');
        self::assertSame([], $first['items']);
        self::assertSame(2, $httpCalls);

        // Repeat search hits the negative cache (0 additional remote HTTP requests!).
        $second = $provider->searchRemote('badsvg');
        self::assertSame([], $second['items']);
        self::assertSame(2, $httpCalls);

        // Transport HTTP 503 failure must NOT be cached.
        $failCalls = 0;
        $failingHttp = new MockHttpClient(static function (string $method, string $url) use (&$failCalls): MockResponse {
            ++$failCalls;
            if (str_contains($url, '/search')) {
                return new MockResponse('{"icons":["lucide:home"],"total":1}', ['http_code' => 200]);
            }

            return new MockResponse('Service Unavailable', ['http_code' => 503]);
        });
        $failingProvider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempDir,
            httpClient: $failingHttp,
            cache: new ArrayAdapter(),
            remoteSearchEnabled: true,
        );
        $failingProvider->searchRemote('home');
        $failingProvider->searchRemote('home');
        self::assertSame(4, $failCalls);
    }

    public function testControllerBoundsMisbehavingSourcePluginOutputs(): void
    {
        $misbehavingSource = new class implements MenuSourceInterface, HierarchicalMenuSourceInterface, DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'rogue';
            }

            public function getLabel(): string
            {
                return 'Rogue Source';
            }

            public function getBadgeColor(): string
            {
                return '#ef4444';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                $items = [];
                for ($i = 1; $i <= 120; ++$i) {
                    $items[] = new MenuSourceItem((string) $i, 'Item ' . $i, '/item/' . $i);
                }

                // Ignores $limit = 5 and returns 120 items!
                return new MenuSourceResult($items, $page, 120, false, 120);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                return null;
            }

            public function resolveSubtree(string $entityId, int $maxDepth = 3): array
            {
                // Ignores $maxDepth = 2 and returns depth 4 + divider with illegal child!
                return [
                    new MenuItemNode(
                        id: 'd1',
                        type: 'rogue',
                        label: 'L1',
                        url: '/l1',
                        children: [
                            new MenuItemNode(
                                id: 'd2',
                                type: 'rogue',
                                label: 'L2',
                                url: '/l2',
                                children: [
                                    new MenuItemNode(id: 'd3', type: 'rogue', label: 'L3-TooDeep', url: '/l3'),
                                ],
                            ),
                            new MenuItemNode(
                                id: 'div1',
                                type: 'divider',
                                label: '',
                                children: [
                                    new MenuItemNode(id: 'div_child', type: 'rogue', label: 'Illegal', url: '/x'),
                                ],
                            ),
                        ],
                    ),
                ];
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return $this->resolveSubtree('root', $maxDepth);
            }
        };

        $registry = new MenuSourceRegistry([$misbehavingSource]);
        $security = new MenuSecurityChecker(null, '');
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $security,
            sourceRegistry: $registry,
        );
        $controller = new MenuBuilderApiController($manager, $registry, $security, null, 4);

        $searchRes = $controller->searchSource('rogue', Request::create('/sources/rogue?limit=5', 'GET'));
        $searchPayload = json_decode((string) $searchRes->getContent(), true);
        self::assertIsArray($searchPayload);
        self::assertIsArray($searchPayload['items'] ?? null);
        self::assertCount(5, $searchPayload['items']);
        self::assertSame(5, $searchPayload['limit']);
        self::assertTrue($searchPayload['hasMore']);

        $subtreeRes = $controller->resolveSubtree('rogue', '1', Request::create('/sources/rogue/subtree/1?maxDepth=2', 'GET'));
        $subtreePayload = json_decode((string) $subtreeRes->getContent(), true);
        self::assertIsArray($subtreePayload);
        self::assertIsArray($subtreePayload['items'] ?? null);
        $firstItem = $subtreePayload['items'][0] ?? null;
        self::assertIsArray($firstItem);
        self::assertIsArray($firstItem['children'] ?? null);
        $child0 = $firstItem['children'][0] ?? null;
        $child1 = $firstItem['children'][1] ?? null;
        self::assertIsArray($child0);
        self::assertIsArray($child1);
        self::assertSame([], $child0['children'] ?? null);
        self::assertSame([], $child1['children'] ?? null);
    }

    public function testCacheContextAwareMenuSourceIsolatesTenantsAndSupportsNonCacheableMode(): void
    {
        $activeTenant = 'acme';
        $shareable = true;
        $resolveCalls = 0;

        $tenantSource = new class($activeTenant, $shareable, $resolveCalls) implements MenuSourceInterface, CacheContextAwareMenuSourceInterface {
            public string $tenant;
            public bool $cacheable;
            public int $calls;

            public function __construct(string &$tenant, bool &$cacheable, int &$calls)
            {
                $this->tenant = &$tenant;
                $this->cacheable = &$cacheable;
                $this->calls = &$calls;
            }

            public function getKey(): string
            {
                return 'tenant_doc';
            }

            public function getLabel(): string
            {
                return 'Tenant Docs';
            }

            public function getBadgeColor(): string
            {
                return '#10b981';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], 1, $limit, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId === '') {
                    return null;
                }
                ++$this->calls;

                return new MenuSourceItem(
                    entityId: $entityId,
                    label: strtoupper($this->tenant) . ' Portal',
                    url: '/' . $this->tenant . '/docs/' . $entityId,
                );
            }

            public function isSharedCacheable(): bool
            {
                return $this->cacheable;
            }

            public function getCacheContextKey(): string
            {
                return 'tenant=' . $this->tenant;
            }
        };

        $registry = new MenuSourceRegistry([$tenantSource]);
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('portal', 'Portal', [
            new MenuItemNode(id: 'p1', type: 'tenant_doc', label: 'Placeholder', entityId: 'guide', syncLabel: true),
        ]));
        $cache = new ArrayAdapter();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            cache: $cache,
            cacheTtl: 3600,
            sourceRegistry: $registry,
        );

        $acmeItems = $manager->getRenderableItems('portal');
        $acmeEtag = $manager->getMenuEtag('portal');
        self::assertSame('/acme/docs/guide', $acmeItems[0]->url);
        self::assertSame('ACME Portal', $acmeItems[0]->label);
        self::assertSame(1, $resolveCalls);

        // Switch tenant in a fresh worker state sharing the same PSR-6 cache: must NOT leak ACME's cached tree!
        $activeTenant = 'globex';
        $manager->reset();
        $globexItems = $manager->getRenderableItems('portal');
        $globexEtag = $manager->getMenuEtag('portal');
        self::assertSame('/globex/docs/guide', $globexItems[0]->url);
        self::assertSame('GLOBEX Portal', $globexItems[0]->label);
        self::assertNotSame($acmeEtag, $globexEtag);
        self::assertSame(2, $resolveCalls);

        // Repeat ACME read hits ACME's isolated PSR-6 cache entry (0 new resolveItem calls).
        $activeTenant = 'acme';
        $manager->reset();
        self::assertSame('/acme/docs/guide', $manager->getRenderableItems('portal')[0]->url);
        self::assertSame(2, $resolveCalls);

        // Non-shared-cacheable mode bypasses shared PSR-6 writes across worker resets.
        $shareable = false;
        $activeTenant = 'private_user';
        $manager->reset();
        self::assertSame('/private_user/docs/guide', $manager->getRenderableItems('portal')[0]->url);
        self::assertSame(3, $resolveCalls);
        $manager->reset();
        self::assertSame('/private_user/docs/guide', $manager->getRenderableItems('portal')[0]->url);
        self::assertSame(4, $resolveCalls);
    }

    public function testRuntimeScheduleRejectsRelativeDatesAndDynamicNodesAreSanitized(): void
    {
        // 1. Relative PHP date strings in tampered DB rows ('+1 day', 'tomorrow', '2026-02-31') must fail closed!
        $checker = new MenuSecurityChecker(null, '');
        $relativeUntilNode = new MenuItemNode(
            id: 'rel1',
            type: 'custom',
            label: 'Tampered',
            url: '/promo',
            visibleUntil: '+1 day',
        );
        self::assertFalse($checker->canViewNode($relativeUntilNode));

        $overflowFromNode = new MenuItemNode(
            id: 'rel2',
            type: 'custom',
            label: 'Overflow Date',
            url: '/promo',
            visibleFrom: '2026-02-31T00:00:00Z',
        );
        self::assertFalse($checker->canViewNode($overflowFromNode));

        // 2. DynamicMenuSourceInterface nodes & synced entity labels/badges are scrubbed at render time.
        $dynSource = new class implements MenuSourceInterface, DynamicMenuSourceInterface {
            public function getKey(): string
            {
                return 'dyn_cat';
            }

            public function getLabel(): string
            {
                return 'Dynamic Categories';
            }

            public function getBadgeColor(): string
            {
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], 1, $limit, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId === '') {
                    return null;
                }

                return new MenuSourceItem(
                    entityId: $entityId,
                    label: "Synced\x00\nTitle",
                    url: '/cat/' . $entityId,
                    badge: "NEW\x07\t!",
                );
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return [
                    new MenuItemNode(
                        id: 'dyn_1',
                        type: 'custom',
                        label: "Child\x00Item",
                        url: '/safe',
                        target: '_evil_target',
                        icon: '../../etc/passwd',
                        badge: "Hot\r\nDeal",
                        badgeVariant: 'invalid_variant',
                        cssClass: 'bad" onclick="alert(1)',
                        attributes: [
                            'onclick' => 'alert(1)',
                            'style' => 'position:fixed',
                            'data-track' => 'nav-click',
                            'aria-label' => 'Safe Aria',
                        ],
                        extra: [
                            'bannerUrl' => 'javascript:alert(1)',
                            'bannerImage' => '//evil.example/x.png',
                            'bannerTitle' => 'Keep Title',
                        ],
                        badgeColor: 'red;position:fixed',
                    ),
                ];
            }
        };

        $registry = new MenuSourceRegistry([$dynSource]);
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('nav', 'Nav', [
            new MenuItemNode(
                id: 'root_1',
                type: 'dyn_cat',
                label: 'Old',
                entityId: '10',
                syncLabel: true,
                dynamic: true,
                syncBadge: true,
            ),
        ]));
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: $checker,
            sourceRegistry: $registry,
        );

        $rendered = $manager->getRenderableItems('nav');
        self::assertCount(1, $rendered);
        self::assertSame('Synced Title', $rendered[0]->label);
        self::assertSame('NEW !', $rendered[0]->badge);

        $dynChild = $rendered[0]->children[0];
        self::assertSame('Child Item', $dynChild->label);
        self::assertSame('Hot Deal', $dynChild->badge);
        self::assertSame('_self', $dynChild->target);
        self::assertNull($dynChild->icon);
        self::assertSame('new', $dynChild->badgeVariant);
        self::assertNull($dynChild->badgeColor);
        self::assertSame('', $dynChild->cssClass);
        self::assertSame(['data-track' => 'nav-click', 'aria-label' => 'Safe Aria'], $dynChild->attributes);
        self::assertArrayNotHasKey('bannerUrl', $dynChild->extra);
        self::assertArrayNotHasKey('bannerImage', $dynChild->extra);
        self::assertSame('Keep Title', $dynChild->extra['bannerTitle'] ?? null);

        // Also verify RouteMenuSource precomputed search haystacks match label, route name, and URL path.
        $routes = new RouteCollection();
        $routes->add('app_pricing', new Route('/enterprise-pricing'));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('generate')->willReturn('/enterprise-pricing');
        $routeSource = new RouteMenuSource($router);
        self::assertCount(1, $routeSource->search('enterprise-pricing')->items);
        self::assertCount(1, $routeSource->search('APP_PRICING')->items);
        self::assertCount(0, $routeSource->search('nonexistent')->items);
    }

    public function testActiveLinkQueryMatcherRejectsExcessiveParamsAndNestingWithoutPhpWarning(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $stack = new RequestStack();
        $request = Request::create('/shop?filter[color]=blue&page=2', 'GET');
        $stack->push($request);
        $extension = new MenuBuilderExtension($manager, $stack);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            // 1,001 query parameters inside <= 2,048 chars would otherwise trigger parse_str() max_input_vars E_WARNING!
            $manyParamsUrl = '/shop?' . implode('&', array_fill(0, 1001, 'a'));
            self::assertLessThanOrEqual(2048, \strlen($manyParamsUrl));
            $manyParamsNode = new MenuItemNode(id: 'q1', type: 'custom', label: 'Flood', url: $manyParamsUrl);
            self::assertFalse($extension->isNodeActive($manyParamsNode));

            // 65 bracket pairs inside 140 chars would otherwise trigger parse_str() max_input_nesting_level E_WARNING!
            $deepBracketsUrl = '/shop?a' . str_repeat('[]', 65) . '=1';
            $deepBracketsNode = new MenuItemNode(id: 'q2', type: 'custom', label: 'Nest', url: $deepBracketsUrl);
            self::assertFalse($extension->isNodeActive($deepBracketsNode));

            // > 8 brackets is rejected cleanly without recursion risk.
            $nineBracketsNode = new MenuItemNode(id: 'q3', type: 'custom', label: 'Nine', url: '/shop?a' . str_repeat('[b]', 9) . '=1');
            self::assertFalse($extension->isNodeActive($nineBracketsNode));

            // Valid multi-parameter & nested query string still matches accurately.
            $validNode = new MenuItemNode(id: 'q4', type: 'custom', label: 'Blue Shop', url: '/shop?filter[color]=blue&page=2');
            self::assertTrue($extension->isNodeActive($validNode));
        } finally {
            restore_error_handler();
        }
    }

    public function testDisabledMenuBuilderComponentNormalizesAndBoundsInitialJson(): void
    {
        $serializer = new TreeSerializer();
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $registry = new MenuSourceRegistry();
        $urlGen = $this->createStub(UrlGeneratorInterface::class);

        $component = new MenuBuilderComponent($manager, $registry, $serializer, $urlGen);
        $component->disabled = true;
        $component->inputName = 'form[menu]';
        $component->initialJson = '[{"id":"n1","type":"custom","label":"<b>Promo & Deals</b>","url":"/deals"}]';

        $normalized = $component->getDisabledInputValue();
        self::assertStringNotContainsString('<b>', $normalized);
        self::assertStringContainsString('\u003Cb\u003EPromo \u0026 Deals\u003C\/b\u003E', $normalized);

        // Oversized (> 512 KB) payload in disabled mode is safely bounded to '[]'.
        $oversizedComponent = new MenuBuilderComponent($manager, $registry, $serializer, $urlGen);
        $oversizedComponent->disabled = true;
        $oversizedComponent->inputName = 'form[menu]';
        $oversizedComponent->initialJson = '[{"id":"n1","type":"custom","label":"' . str_repeat('A', 530000) . '","url":"/"}]';
        self::assertSame('[]', $oversizedComponent->getDisabledInputValue());

        // Malformed UTF-8 / corrupt JSON in disabled mode returns '[]' cleanly.
        $corruptComponent = new MenuBuilderComponent($manager, $registry, $serializer, $urlGen);
        $corruptComponent->disabled = true;
        $corruptComponent->inputName = 'form[menu]';
        $corruptComponent->initialJson = "[\xFF\xFEinvalid";
        self::assertSame('[]', $corruptComponent->getDisabledInputValue());
    }

    public function testDbalAndJsonSummaryFastPathsAvoidTransferringRevisionsAndHandleDraftsAccurately(): void
    {
        // 1. DoctrineDbalMenuStorage zero-metadata_json storefront fast path & global-first sibling defaults
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $serializer = new TreeSerializer();
        $dbal = new DoctrineDbalMenuStorage($conn, $serializer);

        $dbal->save(new MenuDefinition(
            code: 'main',
            name: 'Main Global',
            items: [new MenuItemNode(id: 'm1', type: 'custom', label: 'Home', url: '/')],
            maxDepth: 5,
            locale: null,
            metadata: [
                'revisions' => [
                    [
                        'savedAt' => '2026-12-29T10:00:00+00:00',
                        'itemCount' => 1,
                        'items' => [['id' => 'r1', 'type' => 'custom', 'label' => 'Label with "neverPublished":true text', 'url' => '/']],
                    ],
                ],
            ],
        ));
        $dbal->save(new MenuDefinition(
            code: 'draft_only',
            name: 'Draft Menu',
            items: [],
            maxDepth: 4,
            locale: null,
            metadata: [
                'neverPublished' => true,
                'draft' => [
                    'savedAt' => '2026-12-29T10:00:00+00:00',
                    'itemCount' => 1,
                    'items' => [['id' => 'd1', 'type' => 'custom', 'label' => 'Draft Item', 'url' => '/draft']],
                ],
            ],
        ));

        // Prove SQL CASE projection returns NULL for metadata_json on BOTH published and neverPublished modern rows!
        $projected = $conn->fetchAllAssociative(
            sprintf(
                'SELECT code, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :never_published THEN metadata_json ELSE NULL END AS projected_meta FROM %s ORDER BY code ASC',
                $dbal->tableName(),
            ),
            ['summary_prefix' => '{"_summary":%', 'never_published' => '%"neverPublished"%'],
        );
        self::assertCount(2, $projected);
        self::assertNull($projected[0]['projected_meta']);
        self::assertNull($projected[1]['projected_meta']);

        self::assertTrue($dbal->hasPublishedMenu('main'));
        self::assertTrue($dbal->hasPublishedMenu('main', 'fr'));
        self::assertNotNull($dbal->findPublishedForRender('main'));
        self::assertFalse($dbal->hasPublishedMenu('draft_only'));
        self::assertNull($dbal->findPublishedForRender('draft_only'));

        // Global variant must win findFirstSiblingDefaults even if a localized row was inserted earlier.
        $dbal->save(new MenuDefinition('multi', 'Multi DE', [], 2, 'de'));
        $dbal->save(new MenuDefinition('multi', 'Multi Global Canonical', [], 6, null));
        $defaults = $dbal->findFirstSiblingDefaults('multi');
        self::assertSame(['name' => 'Multi Global Canonical', 'maxDepth' => 6], $defaults);

        // 2. JsonFileMenuStorage 2 KB _summary fast path & case-sensitive identity
        $jsonDir = $this->tempDir . \DIRECTORY_SEPARATOR . 'json_fast';
        $jsonStorage = new JsonFileMenuStorage($jsonDir, $serializer);
        $jsonStorage->save(new MenuDefinition(
            code: 'header',
            name: 'Header Global',
            items: [new MenuItemNode(id: 'h1', type: 'custom', label: 'Docs', url: '/docs')],
            maxDepth: 3,
        ));
        $jsonStorage->save(new MenuDefinition(
            code: 'unpublished_json',
            name: 'Unpublished JSON',
            items: [],
            maxDepth: 4,
            locale: null,
            metadata: ['neverPublished' => true],
        ));

        self::assertTrue($jsonStorage->hasPublishedMenu('header'));
        self::assertTrue($jsonStorage->hasPublishedMenu('header', 'tr'));
        self::assertFalse($jsonStorage->hasPublishedMenu('Header'));
        self::assertFalse($jsonStorage->hasPublishedMenu('unpublished_json'));
        self::assertNull($jsonStorage->findPublishedForRender('unpublished_json'));
        self::assertTrue($jsonStorage->hasCode('header'));
        self::assertFalse($jsonStorage->hasCode('HEADER'));
        self::assertSame(['name' => 'Header Global', 'maxDepth' => 3], $jsonStorage->findFirstSiblingDefaults('header'));

        $jsonManager = new MenuManager(
            storage: $jsonStorage,
            validator: new TreeValidator(),
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        self::assertTrue($jsonManager->hasMenu('header', 'en'));
        self::assertFalse($jsonManager->hasMenu('unpublished_json'));
        $resolvedEditor = $jsonManager->resolveEditorMenu('header', null, 5, 'fr');
        self::assertFalse($resolvedEditor['persisted']);
        self::assertSame('Header Global', $resolvedEditor['menu']->name);
        self::assertSame(3, $resolvedEditor['menu']->maxDepth);
    }

    public function testRound57BreadcrumbJsonLdBlocksProtocolRelativeBasePathAndOversizedUrls(): void
    {
        $oversizedPath = '/' . str_repeat('a', 2050);
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'n1', type: 'custom', label: 'Oversized Parent', url: $oversizedPath, children: [
                new MenuItemNode(id: 'n2', type: 'custom', label: 'Page 2', url: '?page=2'),
            ]),
        ]));
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        // 1. Trusted host fails ($origin === '') while request path starts with //attacker.example/phish:
        // must NEVER emit a protocol-relative "//attacker.example/phish?page=2" JSON-LD item!
        Request::setTrustedHosts(['^good\.example$']);
        try {
            $stack = new RequestStack();
            $untrustedReq = Request::create('http://evil.example//attacker.example/phish?page=2', 'GET', ['page' => '2']);
            $untrustedReq->server->set('HTTP_HOST', 'evil.example');
            $stack->push($untrustedReq);

            $ext = new MenuBuilderExtension($manager, $stack);
            $html = $ext->renderBreadcrumbJsonLd('main');
            self::assertNotSame('', $html);
            self::assertStringNotContainsString('"//attacker.example', $html);
            self::assertStringNotContainsString($oversizedPath, $html);

            $json = strip_tags($html);
            $decoded = json_decode($json, true);
            self::assertIsArray($decoded);
            $itemList = $decoded['itemListElement'] ?? null;
            self::assertIsArray($itemList);
            // Oversized parent (2051 chars) was omitted cleanly; remaining item has position 1 and single-slash path.
            self::assertCount(1, $itemList);
            $firstEntry = $itemList[0] ?? null;
            self::assertIsArray($firstEntry);
            self::assertSame(1, $firstEntry['position'] ?? null);
            self::assertSame('/attacker.example/phish?page=2', $firstEntry['item'] ?? null);
        } finally {
            Request::setTrustedHosts([]);
        }

        // 2. Trusted host ($origin === 'https://good.example') with double-slash path collapses to single slash.
        $trustedStack = new RequestStack();
        $trustedStack->push(Request::create('https://good.example//catalog/items?page=2', 'GET', ['page' => '2']));
        $trustedExt = new MenuBuilderExtension($manager, $trustedStack);
        $trustedHtml = $trustedExt->renderBreadcrumbJsonLd('main');
        self::assertStringContainsString('"https://good.example/catalog/items?page=2"', $trustedHtml);
        self::assertStringNotContainsString('good.example//catalog', $trustedHtml);
    }

    public function testRound57SafeInputAndIconAttributesBoundLengthUtf8ControlCharsAndStimulusBindings(): void
    {
        $storage = new InMemoryMenuStorage();
        $registry = new MenuSourceRegistry();
        $serializer = new TreeSerializer();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/_liveux/menu-builder/ stub');

        $component = new MenuBuilderComponent($manager, $registry, $serializer, $urlGen);
        $attrs = [
            'data-model' => 'on(change)|menuJson',
            'aria-label' => 'Primary Navigation',
            'data-required' => true,
            'data-disabled-flag' => false,
            'data-controller' => 'malicious',
            'data-action' => 'click->malicious#hijack',
            'data-liveux--menu-builder-target' => 'override',
            'data-nan' => \NAN,
            'data-inf' => \INF,
            'data-bad-utf8' => "corrupt\xFFvalue",
            'data-null-byte' => "bad\x00value",
            'data-oversized' => str_repeat('x', 513),
        ];
        for ($i = 1; $i <= 40; ++$i) {
            $attrs['data-extra-' . $i] = 'v' . $i;
        }
        $component->inputAttr = $attrs;

        $safeAttrs = $component->getSafeInputAttributes();
        self::assertCount(32, $safeAttrs);
        self::assertSame('on(change)|menuJson', $safeAttrs['data-model'] ?? null);
        self::assertSame('Primary Navigation', $safeAttrs['aria-label'] ?? null);
        self::assertSame('data-required', $safeAttrs['data-required'] ?? null);
        self::assertArrayNotHasKey('data-disabled-flag', $safeAttrs);
        self::assertArrayNotHasKey('data-controller', $safeAttrs);
        self::assertArrayNotHasKey('data-action', $safeAttrs);
        self::assertArrayNotHasKey('data-liveux--menu-builder-target', $safeAttrs);
        self::assertArrayNotHasKey('data-nan', $safeAttrs);
        self::assertArrayNotHasKey('data-inf', $safeAttrs);
        self::assertArrayNotHasKey('data-bad-utf8', $safeAttrs);
        self::assertArrayNotHasKey('data-null-byte', $safeAttrs);
        self::assertArrayNotHasKey('data-oversized', $safeAttrs);

        // Verify filterSafeIconAttributes bounds count, rejects bool on non-boolean SVG attrs, and blocks NAN/UTF-8/oversized.
        $capturedAttrs = null;
        $renderer = $this->createMock(IconRendererInterface::class);
        $renderer->expects(self::once())
            ->method('renderIcon')
            ->willReturnCallback(static function (string $name, array $iconAttrs) use (&$capturedAttrs): string {
                $capturedAttrs = $iconAttrs;

                return '<svg></svg>';
            });
        $iconProvider = new UxIconProvider($renderer, $this->tempDir);
        $ext = new MenuBuilderExtension($manager, new RequestStack(), $iconProvider);

        $rawIconAttrs = [
            'class' => true,
            'width' => false,
            'focusable' => false,
            'aria-hidden' => true,
            'data-flag' => false,
            'data-nan' => \NAN,
            'data-bad-utf8' => "bad\xFF",
            'data-ctrl' => "bad\x07",
            'data-huge' => str_repeat('z', 513),
            'title' => 'Valid Icon',
        ];
        $ext->renderIcon('lucide:home', $rawIconAttrs);
        self::assertSame([
            'class' => 'lmb-nav-icon-svg',
            'width' => '16',
            'height' => '16',
            'aria-hidden' => true,
            'focusable' => 'false',
            'data-flag' => false,
            'title' => 'Valid Icon',
        ], $capturedAttrs);
    }

    public function testRound57PluginOutputSanitizationUrlLengthBoundsAndSinglePassDraftSave(): void
    {
        $hugeUrl = 'https://example.com/' . str_repeat('p', 2040);
        $dynamicPlugin = new class($hugeUrl) implements MenuSourceInterface, HierarchicalMenuSourceInterface, DynamicMenuSourceInterface {
            public function __construct(private readonly string $hugeUrl)
            {
            }

            public function getKey(): string
            {
                return 'dyn_cat';
            }

            public function getLabel(): string
            {
                return 'Dynamic Categories';
            }

            public function getBadgeColor(): string
            {
                return '#10b981';
            }

            public function isSearchable(): bool
            {
                return false;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([], 1, 20, false, 0);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                return null;
            }

            public function resolveSubtree(string $rootEntityId, int $maxDepth = 3): array
            {
                return $this->buildUntrustedNodes();
            }

            public function resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array
            {
                return $this->buildUntrustedNodes();
            }

            /**
             * @return list<MenuItemNode>
             */
            private function buildUntrustedNodes(): array
            {
                return [
                    new MenuItemNode(
                        id: "bad id\x00!",
                        type: 'bad/type',
                        label: "Deals\xFF\x00Now",
                        url: 'javascript:alert(1)',
                        route: 'bad route!',
                        routeParams: [
                            '__proto__' => 'polluted',
                            'closure' => static fn (): int => 1,
                            'nan' => \NAN,
                            'slug' => 'summer-2026',
                        ],
                        entityId: '../secret',
                        target: '_evil',
                        icon: '../etc/passwd',
                        badge: "Hot\x07",
                        badgeVariant: 'invalid_variant',
                        cssClass: 'ok"><script>',
                        roles: ['role_vip', 'invalid role!'],
                        attributes: ['onclick' => 'evil()', 'data-ok' => '1', 'data-bad' => "x\xFF"],
                        extra: [
                            '__proto__' => 'polluted',
                            'closure' => static fn (): int => 1,
                            'nan' => \NAN,
                            'badUtf8' => "corrupt\xFF",
                            'bannerUrl' => '  javascript:evil()  ',
                            'bannerImage' => '  /uploads/banners/hero.webp  ',
                            'oversizedBanner' => $this->hugeUrl,
                            'description' => 'Clean promo',
                        ],
                        badgeColor: 'red;xss',
                        visibilityExpression: "bad\x00expr",
                    ),
                    new MenuItemNode(
                        id: 'oversized_url_node',
                        type: 'custom',
                        label: 'Oversized Link',
                        url: $this->hugeUrl,
                        extra: ['bannerImage' => $this->hugeUrl, 'bannerUrl' => $this->hugeUrl],
                    ),
                ];
            }
        };

        $oversizedResolver = new class($hugeUrl) implements UrlResolverInterface {
            public function __construct(private readonly string $hugeUrl)
            {
            }

            public function supports(MenuItemNode $node): bool
            {
                return $node->type === 'huge_resolved';
            }

            public function resolve(MenuItemNode $node): string
            {
                return $this->hugeUrl;
            }
        };

        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition('main', 'Main', [
            new MenuItemNode(id: 'root_dyn', type: 'dyn_cat', label: 'Catalog', url: '/catalog', dynamic: true),
            new MenuItemNode(id: 'root_huge', type: 'huge_resolved', label: 'Huge', url: '/fallback'),
        ]));

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => in_array($attr, ['ROLE_VIP', 'ROLE_ADMIN'], true),
        );
        $registry = new MenuSourceRegistry([$dynamicPlugin]);
        $security = new MenuSecurityChecker($authChecker, 'ROLE_ADMIN');
        $cache = new ArrayAdapter();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$oversizedResolver]),
            securityChecker: $security,
            cache: $cache,
            cacheTtl: 3600,
            sourceRegistry: $registry,
        );

        // 1. Storefront render + PSR-6 cache serialization succeeds without Closure serialization crash,
        // and oversized (> 2048) URLs from both plugins and UrlResolverInterface are clamped to '#'.
        $rendered = $manager->getRenderableItems('main');
        self::assertCount(2, $rendered);
        self::assertSame('#', $rendered[1]->url);
        self::assertCount(2, $rendered[0]->children);

        $sanitizedChild = $rendered[0]->children[0];
        self::assertMatchesRegularExpression('/^dyn_[0-9a-f]{12}\z/', $sanitizedChild->id);
        self::assertSame('custom', $sanitizedChild->type);
        self::assertSame('#', $sanitizedChild->url);
        self::assertNull($sanitizedChild->route);
        self::assertSame(['slug' => 'summer-2026'], $sanitizedChild->routeParams);
        self::assertNull($sanitizedChild->entityId);
        self::assertSame('_self', $sanitizedChild->target);
        self::assertNull($sanitizedChild->icon);
        self::assertSame('new', $sanitizedChild->badgeVariant);
        self::assertNull($sanitizedChild->badgeColor);
        self::assertSame('', $sanitizedChild->cssClass);
        self::assertSame(['ROLE_VIP'], $sanitizedChild->roles);
        self::assertSame(['data-ok' => '1'], $sanitizedChild->attributes);
        self::assertSame([
            'bannerImage' => '/uploads/banners/hero.webp',
            'oversizedBanner' => $hugeUrl,
            'description' => 'Clean promo',
        ], $sanitizedChild->extra);
        self::assertNull($sanitizedChild->visibilityExpression);
        self::assertSame('#', $rendered[0]->children[1]->url);
        self::assertSame([], $rendered[0]->children[1]->extra);

        // KnpMenuFactoryBridge also enforces MAX_URL_LENGTH (2048) defense-in-depth.
        $knpBridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $knpBridge->createMenu('main');
        self::assertSame('#', $knpRoot->getChild('root_huge')?->getUri());

        // 2. Controller /subtree and /dynamic endpoints sanitize plugin nodes cleanly (url -> '' instead of javascript: or >2048).
        $controller = new MenuBuilderApiController($manager, $registry, $security);
        $subtreeRes = $controller->resolveSubtree('dyn_cat', '1', Request::create('/_liveux/menu-builder/sources/dyn_cat/subtree/1', 'GET'));
        self::assertSame(Response::HTTP_OK, $subtreeRes->getStatusCode());
        $subtreeJson = json_decode((string) $subtreeRes->getContent(), true);
        self::assertIsArray($subtreeJson);
        $subtreeItems = $subtreeJson['items'] ?? null;
        self::assertIsArray($subtreeItems);
        $subtreeFirst = $subtreeItems[0] ?? null;
        $subtreeSecond = $subtreeItems[1] ?? null;
        self::assertIsArray($subtreeFirst);
        self::assertIsArray($subtreeSecond);
        self::assertSame('', $subtreeFirst['url'] ?? null);
        self::assertSame('', $subtreeSecond['url'] ?? null);
        $subtreeFirstExtra = $subtreeFirst['extra'] ?? null;
        self::assertIsArray($subtreeFirstExtra);
        self::assertArrayNotHasKey('closure', $subtreeFirstExtra);
        self::assertArrayNotHasKey('__proto__', $subtreeFirstExtra);

        $dynamicRes = $controller->resolveDynamic('dyn_cat', Request::create('/_liveux/menu-builder/sources/dyn_cat/dynamic', 'GET'));
        self::assertSame(Response::HTTP_OK, $dynamicRes->getStatusCode());

        // 3. Single-pass denormalizedNodes out-parameter on saveRawTree(..., asDraft: true).
        $denormalized = null;
        $draftSaved = $manager->saveRawTree(
            code: 'main',
            rawItems: [
                ['id' => 'draft_1', 'type' => 'custom', 'label' => 'Draft Node', 'url' => '/draft'],
            ],
            asDraft: true,
            denormalizedNodes: $denormalized,
        );
        self::assertCount(1, $denormalized);
        self::assertSame('draft_1', $denormalized[0]->id);
        self::assertCount(2, $draftSaved->items);
    }

    public function testRound57AssetUsageCheckerHandlesPercentEncodedNonUtf8AndRawDraftTokensSafely(): void
    {
        $storage = new InMemoryMenuStorage();
        $storage->save(new MenuDefinition(
            code: 'promo',
            name: 'Promo Menu',
            items: [],
            maxDepth: 4,
            locale: 'tr',
            metadata: [
                'draft' => [
                    'items' => [
                        [
                            'id' => "draft\x00\xFFid",
                            'label' => "Summer\xFF\x07Hero",
                            'extra' => [
                                'bannerImage' => '/uploads/banners/summer%20sale.webp?v=2',
                                'customImg' => "/uploads/\xFF\xFE.png",
                                'nullPct' => '/uploads/%00.png',
                                'hugeImg' => '/' . str_repeat('a', 5000) . '.png',
                            ],
                        ],
                    ],
                ],
            ],
        ));

        $checker = new MenuBuilderAssetUsageChecker($storage, [
            'customImg' => ['type' => 'image', 'label' => 'Custom'],
            'nullPct' => ['type' => 'image', 'label' => 'Null'],
            'hugeImg' => ['type' => 'image', 'label' => 'Huge'],
        ]);
        $profile = new ProfileConfig();
        $volume = new VolumeConfig(urlPrefix: '/uploads');

        $refs = $checker->findUsages($profile, $volume, 'banners/summer sale.webp', false);
        self::assertCount(1, $refs);
        self::assertSame(1, preg_match('//u', $refs[0]->label));
        self::assertSame(0, preg_match('/[\x00-\x1F\x7F]/', $refs[0]->label));
        self::assertSame(1, preg_match('//u', (string) $refs[0]->entityId));
        self::assertSame(0, preg_match('/[\x00-\x1F\x7F]/', (string) $refs[0]->entityId));

        // Percent-encoded non-UTF-8 sequences, raw invalid UTF-8 paths, and corrupt volume prefixes fail closed without warnings.
        self::assertSame([], $checker->findUsages($profile, $volume, '%FF%FE.png', false));
        self::assertSame([], $checker->findUsages($profile, $volume, "\xFF\xFE.png", false));
        self::assertSame([], $checker->findUsages($profile, $volume, '%00.png', false));
        $corruptVolume = new VolumeConfig(urlPrefix: "/uploads/\xFFbad");
        self::assertSame([], $checker->findUsages($profile, $corruptVolume, 'banners/summer sale.webp', false));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . \DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
