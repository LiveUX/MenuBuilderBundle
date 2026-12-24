<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use Knp\Menu\MenuFactory;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuExpressionEvaluator;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Source\RouteMenuSource;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ProFeaturesTest extends TestCase
{
    public function testRouteMenuSourceFiltersHumanizesSearchesAndResolves(): void
    {
        $collection = new RouteCollection();
        $collection->add('app_about_us', new Route('/about-us', [], [], [], '', [], ['GET']));
        $collection->add('app_contact', new Route('/contact'));
        $collection->add('app_catalog_page', new Route('/catalog/{page}', ['page' => 1]));
        $collection->add('app_product_show', new Route('/product/{slug}'));
        $collection->add('app_form_submit', new Route('/contact/submit', [], [], [], '', [], ['POST']));
        $collection->add('_profiler_home', new Route('/_profiler'));
        $collection->add('panel_dashboard', new Route('/panel'));
        $collection->add('api_health', new Route('/api/health'));

        $router = new class($collection) implements RouterInterface {
            private RequestContext $context;

            public function __construct(private readonly RouteCollection $routes)
            {
                $this->context = new RequestContext();
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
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
                $route = $this->routes->get($name);
                if ($route === null) {
                    throw new \RuntimeException('Missing route');
                }

                return str_replace('{page}', '1', $route->getPath());
            }

            /**
             * @return array<string, mixed>
             */
            public function match(string $pathinfo): array
            {
                return [];
            }
        };

        $source = new RouteMenuSource($router, 'Uygulama Rotaları');

        self::assertSame(RouteMenuSource::KEY, $source->getKey());
        self::assertSame('Uygulama Rotaları', $source->getLabel());

        $all = $source->search('', 1, 20);
        self::assertSame(3, $all->total);
        self::assertFalse($all->hasMore);

        $ids = array_map(static fn (MenuSourceItem $i): string => $i->entityId, $all->items);
        self::assertSame(['app_about_us', 'app_catalog_page', 'app_contact'], $ids);
        self::assertSame('About Us', $all->items[0]->label);
        self::assertSame('/about-us', $all->items[0]->url);
        self::assertSame('app_about_us', $all->items[0]->route);

        $filtered = $source->search('contact', 1, 20);
        self::assertSame(1, $filtered->total);
        self::assertSame('app_contact', $filtered->items[0]->entityId);

        $paged = $source->search('', 1, 2);
        self::assertCount(2, $paged->items);
        self::assertTrue($paged->hasMore);

        self::assertNotNull($source->resolveItem('app_contact'));
        self::assertNull($source->resolveItem('app_product_show'));
        self::assertNull($source->resolveItem('panel_dashboard'));
        self::assertNull($source->resolveItem('app_form_submit'));
    }

    public function testExpressionEvaluatorAndSecurityCheckerEvaluateAndFailClosed(): void
    {
        $auth = $this->createStub(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, ['ROLE_VIP', 'IS_AUTHENTICATED_REMEMBERED'], true),
        );

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('vip@example.com', null, ['ROLE_VIP']), 'main', ['ROLE_VIP']));

        $requestStack = new RequestStack();
        $req = Request::create('https://shop.example.com/promo/spring');
        $req->setLocale('tr');
        $requestStack->push($req);

        $evaluator = new MenuExpressionEvaluator($auth, $tokenStorage, $requestStack);
        $checker = new MenuSecurityChecker($auth, 'ROLE_ADMIN', $tokenStorage, $evaluator);

        self::assertTrue($checker->isExpressionLanguageAvailable());
        self::assertSame('vip@example.com', $checker->getCurrentUserIdentifier());

        $allowedNode = new MenuItemNode(
            id: 'e1',
            type: 'custom',
            label: 'VIP TR Promo',
            url: '/vip',
            visibilityExpression: "is_granted('ROLE_VIP') and locale == 'tr' and path starts with '/promo' and user == 'vip@example.com'",
        );
        self::assertTrue($checker->canViewNode($allowedNode));

        $guestOnlyNode = new MenuItemNode(
            id: 'e2',
            type: 'custom',
            label: 'Guest Offer',
            url: '/register',
            visibilityExpression: 'is_guest()',
        );
        self::assertFalse($checker->canViewNode($guestOnlyNode));

        $brokenSyntaxNode = new MenuItemNode(
            id: 'e3',
            type: 'custom',
            label: 'Broken Expr',
            url: '/broken',
            visibilityExpression: 'is_granted(=== INVALID',
        );
        self::assertFalse($checker->canViewNode($brokenSyntaxNode));

        // Fail closed when evaluator is absent
        $checkerWithoutEvaluator = new MenuSecurityChecker($auth, 'ROLE_ADMIN', $tokenStorage, null);
        self::assertFalse($checkerWithoutEvaluator->isExpressionLanguageAvailable());
        self::assertFalse($checkerWithoutEvaluator->canViewNode($allowedNode));
    }

    public function testSyncBadgeCustomBadgeColorValidationAndKnpExtras(): void
    {
        $source = new class implements MenuSourceInterface {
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
                return '#6366f1';
            }

            public function isSearchable(): bool
            {
                return true;
            }

            public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
            {
                return new MenuSourceResult([
                    new MenuSourceItem(
                        entityId: '10',
                        label: 'Katalog',
                        url: '/katalog',
                        badge: '42',
                    ),
                ], 1, 20, false, 1);
            }

            public function resolveItem(string $entityId): ?MenuSourceItem
            {
                if ($entityId !== '10') {
                    return null;
                }

                return new MenuSourceItem(
                    entityId: '10',
                    label: 'Katalog',
                    url: '/katalog',
                    badge: '42',
                );
            }
        };

        $registry = new MenuSourceRegistry([$source]);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([new SourceEntityUrlResolver($registry)]),
            securityChecker: new MenuSecurityChecker(null, ''),
            sourceRegistry: $registry,
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'cat10',
                'type' => 'category',
                'entityId' => '10',
                'label' => 'Katalog',
                'url' => '/old',
                'badge' => '3',
                'badgeVariant' => 'custom',
                'badgeColor' => '#e11d48',
                'syncBadge' => true,
            ],
            [
                'id' => 'cat10_static',
                'type' => 'category',
                'entityId' => '10',
                'label' => 'Sabit Rozet',
                'url' => '/old',
                'badge' => 'HOT',
                'badgeVariant' => 'warning',
                'syncBadge' => false,
            ],
        ]);

        $items = $manager->getRenderableItems('main');
        self::assertSame('42', $items[0]->badge);
        self::assertSame('#e11d48', $items[0]->badgeColor);
        self::assertSame('HOT', $items[1]->badge);

        // KnpMenu bridge extras check
        $knpBridge = new KnpMenuFactoryBridge(new MenuFactory(), $manager);
        $knpRoot = $knpBridge->createMenu('main');
        $knpFirst = $knpRoot->getChild('cat10');
        self::assertNotNull($knpFirst);
        self::assertSame('#e11d48', $knpFirst->getExtra('badgeColor'));
        self::assertTrue($knpFirst->getExtra('syncBadge'));

        // Validator rejects invalid badgeColor & overly long expression
        $validator = new TreeValidator();
        try {
            $validator->validate([
                new MenuItemNode(
                    id: 'bad_color',
                    type: 'custom',
                    label: 'Bad',
                    url: '/bad',
                    badgeVariant: 'custom',
                    badgeColor: 'red;background:url(x)',
                ),
            ], 4);
            self::fail('Expected InvalidMenuTreeException for invalid badgeColor.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('badgeColor', $e->getMessage());
        }

        try {
            $validator->validate([
                new MenuItemNode(
                    id: 'bad_expr',
                    type: 'custom',
                    label: 'Bad Expr',
                    url: '/bad',
                    visibilityExpression: str_repeat('a', 260),
                ),
            ], 4);
            self::fail('Expected InvalidMenuTreeException for overly long visibilityExpression.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('visibilityExpression', $e->getMessage());
        }
    }

    public function testMegaMenuPromoBannerColumnsAndSafeUrlGuards(): void
    {
        $storage = new InMemoryMenuStorage();
        $serializer = new TreeSerializer();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: $serializer,
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        // Layer 1 (Save-time guard): unsafe extra.bannerUrl is rejected by TreeValidator.
        try {
            $manager->saveRawTree('mega_bad', [
                [
                    'id' => 'root_bad',
                    'type' => 'custom',
                    'label' => 'Güvenlik Testi',
                    'url' => '/safe',
                    'extra' => [
                        'bannerImage' => '//evil.com/tracker.png',
                        'bannerTitle' => 'XSS Guard',
                        'bannerUrl' => 'javascript:alert(1)',
                        'bannerCta' => 'Click Me',
                    ],
                ],
            ]);
            self::fail('Expected InvalidMenuTreeException for unsafe banner URL.');
        } catch (InvalidMenuTreeException $e) {
            self::assertStringContainsString('banner', $e->getMessage());
        }

        // Layer 2 (Render-time defense-in-depth): even if unsafe URLs exist in legacy storage, mega.html.twig blocks them.
        $storage->save(new MenuDefinition(
            code: 'mega_test',
            name: 'Mega Test',
            items: $serializer->denormalizeItems([
                [
                    'id' => 'root1',
                    'type' => 'custom',
                    'label' => 'Ürünler',
                    'url' => '/urunler',
                    'badge' => 'ÖZEL',
                    'badgeVariant' => 'custom',
                    'badgeColor' => '#7c3aed',
                    'extra' => [
                        'megaColumns' => '4',
                        'bannerImage' => '/images/promo-spring.jpg',
                        'bannerTitle' => 'Bahar Kampanyası',
                        'bannerText' => '%25 indirim fırsatı',
                        'bannerUrl' => '/kampanya/bahar',
                        'bannerCta' => 'İncele',
                    ],
                    'children' => [
                        ['id' => 'col1', 'type' => 'heading', 'label' => 'Tekstil', 'url' => ''],
                    ],
                ],
                [
                    'id' => 'root2',
                    'type' => 'custom',
                    'label' => 'Güvenlik Testi',
                    'url' => '/safe',
                    'extra' => [
                        'bannerImage' => '//evil.com/tracker.png',
                        'bannerTitle' => 'XSS Guard',
                        'bannerUrl' => 'javascript:alert(1)',
                        'bannerCta' => 'Click Me',
                    ],
                ],
            ]),
        ));

        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 3) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $extension = new MenuBuilderExtension($manager, new RequestStack());
        $twig->addExtension($extension);

        $html = html_entity_decode($extension->renderMenu($twig, 'mega_test', ['preset' => 'mega']), \ENT_QUOTES | \ENT_HTML5);

        self::assertStringContainsString('lmb-mega-cols-4', $html);
        self::assertStringContainsString('--lmb-mega-cols:4;', $html);
        self::assertStringContainsString('background:#7c3aed;color:#ffffff;', $html);
        self::assertStringContainsString('<aside class="lmb-mega-banner" aria-label="Bahar Kampanyası">', $html);
        self::assertStringContainsString('src="/images/promo-spring.jpg"', $html);
        self::assertStringContainsString('Bahar Kampanyası', $html);
        self::assertStringContainsString('href="/kampanya/bahar"', $html);
        self::assertStringContainsString('İncele', $html);

        // Unsafe banner URLs (javascript: and protocol-relative //evil.com) must NOT render
        self::assertStringNotContainsString('javascript:alert(1)', $html);
        self::assertStringNotContainsString('//evil.com/tracker.png', $html);
    }

    public function testAuditLogCapturesSavedByAndLocaleApiLoadsMenus(): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('editor@promosyon8.test', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));

        $security = new MenuSecurityChecker(null, '', $tokenStorage);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $security,
        );

        // 1. Save TR v1 and v2 -> revision 0 should carry savedBy
        $manager->saveRawTree('main', [
            ['id' => 'tr1', 'type' => 'custom', 'label' => 'Anasayfa', 'url' => '/'],
        ], locale: 'tr');

        $savedV2 = $manager->saveRawTree('main', [
            ['id' => 'tr1', 'type' => 'custom', 'label' => 'Anasayfa', 'url' => '/'],
            ['id' => 'tr2', 'type' => 'custom', 'label' => 'İletişim', 'url' => '/iletisim'],
        ], locale: 'tr');

        self::assertSame('editor@promosyon8.test', $savedV2->metadata['lastSavedBy'] ?? null);
        $revisions = $manager->getRevisions('main', 'tr');
        self::assertCount(1, $revisions);
        self::assertSame('editor@promosyon8.test', $revisions[0]['savedBy'] ?? null);

        // 2. Save Draft on EN -> draft metadata should carry savedBy
        $draftEn = $manager->saveRawTree('main', [
            ['id' => 'en1', 'type' => 'custom', 'label' => 'Home Draft', 'url' => '/en'],
        ], locale: 'en', asDraft: true);

        $draftMeta = $draftEn->metadata['draft'] ?? null;
        self::assertIsArray($draftMeta);
        self::assertSame('editor@promosyon8.test', $draftMeta['savedBy'] ?? null);

        // 3. Locale summaries check
        $summaries = $manager->getLocaleSummaries('main', ['tr', 'en', 'de']);
        self::assertCount(3, $summaries);
        self::assertSame(['locale' => 'tr', 'itemCount' => 2, 'hasDraft' => false], $summaries[0]);
        self::assertSame(['locale' => 'en', 'itemCount' => 1, 'hasDraft' => true], $summaries[1]);
        self::assertSame(['locale' => 'de', 'itemCount' => 0, 'hasDraft' => false], $summaries[2]);

        // 4. GET /menu/{code}?locale=... endpoint check
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $security,
        );

        $resEn = $controller->loadMenu('main', Request::create('/menu/main?locale=en'));
        self::assertSame(Response::HTTP_OK, $resEn->getStatusCode());
        $dataEn = json_decode((string) $resEn->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($dataEn);
        self::assertSame('en', $dataEn['locale']);
        self::assertTrue($dataEn['hasDraft']);
        self::assertIsArray($dataEn['items']);
        self::assertCount(1, $dataEn['items']);
        self::assertIsArray($dataEn['items'][0]);
        self::assertSame('Home Draft', $dataEn['items'][0]['label']);

        $resDe = $controller->loadMenu('main', Request::create('/menu/main?locale=de'));
        self::assertSame(Response::HTTP_OK, $resDe->getStatusCode());
        $dataDe = json_decode((string) $resDe->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($dataDe);
        self::assertSame('de', $dataDe['locale']);
        self::assertSame([], $dataDe['items']);
    }
}
