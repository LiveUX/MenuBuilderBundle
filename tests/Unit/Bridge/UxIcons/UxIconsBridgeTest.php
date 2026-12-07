<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Bridge\UxIcons;

use LiveUX\MenuBuilderBundle\Bridge\UxIcons\MenuIconFinder;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\UxIconProvider;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\Icons\IconRendererInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class UxIconsBridgeTest extends TestCase
{
    private string $tempIconDir;

    protected function setUp(): void
    {
        $this->tempIconDir = sys_get_temp_dir() . '/liveux_mb_icons_' . bin2hex(random_bytes(5));
        mkdir($this->tempIconDir . '/lucide', 0777, true);
        file_put_contents($this->tempIconDir . '/lucide/home.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M3 10L12 3l9 7"/></svg>');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempIconDir);
    }

    public function testIconifySearchSanitizesSvgCachesAndReportsLockStatus(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturnCallback(
            static fn (string $name): string => sprintf('<svg data-icon="%s"></svg>', $name),
        );
        $callCount = 0;

        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$callCount): MockResponse {
            ++$callCount;
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode([
                    'icons' => ['lucide:home', 'lucide:rocket'],
                    'total' => 2,
                ], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode([
                'width' => 24,
                'height' => 24,
                'icons' => [
                    'home' => ['body' => '<path d="M3 10L12 3l9 7"/>'],
                    'rocket' => ['body' => '<path d="M4 4l16 16" onload="alert(1)"/><script>alert(2)</script>'],
                ],
            ], \JSON_THROW_ON_ERROR));
        });

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempIconDir,
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
            remoteSearchEnabled: true,
            remotePrefixes: ['lucide'],
        );

        self::assertTrue($provider->isRemoteSearchAvailable());
        self::assertTrue($provider->isLockAllowed());
        self::assertSame(['items' => [], 'total' => 0], $provider->searchRemote('a'));

        $result = $provider->searchRemote('ro', 'lucide', 10);
        self::assertSame(2, $result['total']);
        self::assertCount(2, $result['items']);
        self::assertTrue($result['items'][0]['locked']);
        self::assertFalse($result['items'][1]['locked']);
        self::assertSame('lucide:rocket', $result['items'][1]['name']);
        self::assertStringContainsString('<path d="M4 4l16 16"', $result['items'][1]['svg']);
        self::assertStringNotContainsString('<script>', $result['items'][1]['svg']);
        self::assertStringNotContainsString('onload=', $result['items'][1]['svg']);
        self::assertSame(2, $callCount);

        // Second identical search hits cache (0 extra HTTP requests).
        $cached = $provider->searchRemote('ro', 'lucide', 10);
        self::assertSame($result, $cached);
        self::assertSame(2, $callCount);

        // Rejects path traversal / invalid icon names cleanly.
        self::assertSame('', $provider->render('../etc/passwd'));
        self::assertFalse($provider->lockIcon('../etc/passwd')['locked']);
    }

    public function testLockIconImportsCleanSvgToLocalIconDirAndIsIdempotent(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturnCallback(
            static fn (string $name): string => sprintf('<svg data-icon="%s"></svg>', $name),
        );

        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'width' => 24,
            'height' => 24,
            'icons' => [
                'rocket' => [
                    'body' => '<path d="M5 12h14" onclick="alert(1)"/>',
                ],
            ],
        ], \JSON_THROW_ON_ERROR)));

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempIconDir,
            httpClient: $httpClient,
            allowLock: true,
        );

        self::assertFalse($provider->isIconLocked('lucide:rocket'));
        $locked = $provider->lockIcon('lucide:rocket');
        self::assertTrue($locked['locked']);
        self::assertFalse($locked['alreadyLocked']);
        self::assertSame('lucide/rocket.svg', $locked['path']);

        $writtenFile = $this->tempIconDir . '/lucide/rocket.svg';
        self::assertFileExists($writtenFile);
        $svgContent = (string) file_get_contents($writtenFile);
        self::assertStringContainsString('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">', $svgContent);
        self::assertStringContainsString('<path d="M5 12h14"', $svgContent);
        self::assertStringNotContainsString('onclick=', $svgContent);
        self::assertTrue($provider->isIconLocked('lucide:rocket'));

        // Locking an already locked icon returns alreadyLocked=true without rewriting.
        $secondLock = $provider->lockIcon('lucide:rocket');
        self::assertTrue($secondLock['locked']);
        self::assertTrue($secondLock['alreadyLocked']);

        // When allowLock is disabled, new icons cannot be written.
        $readOnlyProvider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempIconDir,
            httpClient: $httpClient,
            allowLock: false,
        );
        self::assertFalse($readOnlyProvider->isLockAllowed());
        self::assertFalse($readOnlyProvider->lockIcon('lucide:flame')['locked']);
    }

    public function testMenuIconFinderCollectsLiveAndDraftMenuIcons(): void
    {
        $storage = new InMemoryMenuStorage();
        $manager = new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'i1',
                'type' => 'custom',
                'label' => 'Home',
                'url' => '/',
                'icon' => 'lucide:home',
                'children' => [
                    ['id' => 'i2', 'type' => 'custom', 'label' => 'Shop', 'url' => '/shop', 'icon' => 'lucide:shopping-bag'],
                ],
            ],
        ]);
        $manager->saveRawTree('main', [
            ['id' => 'd1', 'type' => 'custom', 'label' => 'Draft', 'url' => '/d', 'icon' => 'tabler:star'],
            ['id' => 'd2', 'type' => 'custom', 'label' => 'CssClassIcon', 'url' => '/b', 'icon' => 'fa-solid fa-home'],
        ], asDraft: true);

        $finder = new MenuIconFinder($storage);
        $icons = [];
        foreach ($finder->icons() as $icon) {
            $icons[] = $icon;
        }
        sort($icons);

        self::assertSame(['lucide:home', 'lucide:shopping-bag', 'tabler:star'], $icons);
    }

    public function testTwigIconFunctionPresetsAndApiEndpoints(): void
    {
        $renderer = $this->createStub(IconRendererInterface::class);
        $renderer->method('renderIcon')->willReturnCallback(
            static fn (string $name): string => sprintf('<svg class="ux-svg" data-icon="%s"></svg>', $name),
        );

        $httpClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            if (str_contains($url, '/search')) {
                return new MockResponse(json_encode([
                    'icons' => ['lucide:home'],
                    'total' => 1,
                ], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(json_encode([
                'width' => 24,
                'height' => 24,
                'icons' => [
                    'home' => ['body' => '<path d="M3 10L12 3l9 7"/>'],
                    'sparkles' => ['body' => '<path d="M12 2l2 7 7 2-7 2-2 7-2-7-7-2 7-2z"/>'],
                ],
            ], \JSON_THROW_ON_ERROR));
        });

        $provider = new UxIconProvider(
            iconRenderer: $renderer,
            iconDir: $this->tempIconDir,
            httpClient: $httpClient,
            cache: new ArrayAdapter(),
        );

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $manager->saveRawTree('main', [
            ['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/', 'icon' => 'lucide:home'],
        ]);

        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/'));

        // With UX Icons provider wired: renders inline SVG in all presets.
        $ext = new MenuBuilderExtension($manager, $requestStack, $provider);
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 4) . '/templates', 'LiveUXMenuBuilder');
        $twig = new Environment($loader);
        $twig->addExtension($ext);

        foreach (['navbar', 'mega', 'footer', 'mobile_accordion', 'sitemap'] as $preset) {
            $html = $ext->renderMenu($twig, 'main', ['preset' => $preset]);
            self::assertStringContainsString('data-icon="lucide:home"', $html, sprintf('Preset "%s" should render UX icon SVG', $preset));
        }

        // Without UX Icons provider: safe CSS icon fallback works & XSS is blocked.
        $extNoUx = new MenuBuilderExtension($manager, $requestStack, null);
        self::assertSame('<i class="fa-solid fa-home" aria-hidden="true"></i>', $extNoUx->renderIcon('fa-solid fa-home'));
        self::assertSame('', $extNoUx->renderIcon('fa-home" onclick="alert(1)'));

        // API endpoints: Iconify search, preview, and POST /icons/lock.
        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry([]),
            securityChecker: new MenuSecurityChecker(null, ''),
            iconProvider: $provider,
        );

        $searchRes = $controller->searchIcons(Request::create('/icons?q=home&prefix=lucide'));
        self::assertSame(Response::HTTP_OK, $searchRes->getStatusCode());
        $searchJson = json_decode((string) $searchRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($searchJson);
        self::assertTrue($searchJson['available']);
        self::assertTrue($searchJson['allowLock']);
        self::assertSame(1, $searchJson['total']);

        $previewRes = $controller->previewIcon(Request::create('/icons/preview?name=lucide:home'));
        self::assertSame(Response::HTTP_OK, $previewRes->getStatusCode());
        $previewJson = json_decode((string) $previewRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($previewJson);
        self::assertTrue($previewJson['locked']);

        $lockReq = Request::create('/icons/lock', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'name' => 'lucide:sparkles',
        ], \JSON_THROW_ON_ERROR));
        $lockRes = $controller->lockIcon($lockReq);
        self::assertSame(Response::HTTP_OK, $lockRes->getStatusCode());
        $lockJson = json_decode((string) $lockRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($lockJson);
        self::assertTrue($lockJson['locked']);
        self::assertFileExists($this->tempIconDir . '/lucide/sparkles.svg');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
