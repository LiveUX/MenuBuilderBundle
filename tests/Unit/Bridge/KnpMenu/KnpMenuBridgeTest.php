<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Bridge\KnpMenu;

use Knp\Menu\MenuFactory;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\KnpMenuFactoryBridge;
use LiveUX\MenuBuilderBundle\Bridge\KnpMenu\LiveUXKnpMenuProvider;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use PHPUnit\Framework\TestCase;

final class KnpMenuBridgeTest extends TestCase
{
    public function testProviderMapsNestedTreeAndEnforcesPrefix(): void
    {
        if (!class_exists(MenuFactory::class)) {
            self::markTestSkipped('knplabs/knp-menu is not installed.');
        }

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'home',
                'type' => 'custom',
                'label' => 'Ana Sayfa',
                'url' => '/',
                'cssClass' => 'nav-home',
                'icon' => 'lucide:home',
                'badge' => 'Yeni',
                'badgeVariant' => 'new',
                'attributes' => ['data-track' => 'home-click'],
                'visible' => true,
            ],
            [
                'id' => 'ext',
                'type' => 'custom',
                'label' => 'Katalog PDF',
                'url' => 'https://example.com/katalog.pdf',
                'target' => '_blank',
                'attributes' => ['rel' => 'sponsored'],
                'visible' => true,
                'children' => [
                    [
                        'id' => 'sub1',
                        'type' => 'custom',
                        'label' => '2026 Baskı',
                        'url' => '/katalog/2026',
                        'visible' => true,
                    ],
                ],
            ],
            [
                'id' => 'hidden_item',
                'type' => 'custom',
                'label' => 'Taslak',
                'url' => '/taslak',
                'visible' => false,
            ],
        ], locale: null);

        $factory = new MenuFactory();
        $bridge = new KnpMenuFactoryBridge($factory, $manager);
        $provider = new LiveUXKnpMenuProvider($bridge, $manager);

        self::assertTrue($provider->has('liveux:main', ['locale' => 'tr']));
        self::assertFalse($provider->has('main'));
        self::assertFalse($provider->has('liveux:nonexistent'));

        $root = $provider->get('liveux:main', ['locale' => 'tr']);
        self::assertCount(2, $root->getChildren());

        $home = $root->getChild('home');
        self::assertNotNull($home);
        self::assertSame('Ana Sayfa', $home->getLabel());
        self::assertSame('/', $home->getUri());
        self::assertSame('nav-home', $home->getAttribute('class'));
        self::assertSame('home-click', $home->getLinkAttribute('data-track'));
        self::assertSame('lucide:home', $home->getExtra('icon'));
        self::assertSame('Yeni', $home->getExtra('badge'));
        self::assertFalse($home->getExtra('safe_label'));

        $ext = $root->getChild('ext');
        self::assertNotNull($ext);
        self::assertSame('_blank', $ext->getLinkAttribute('target'));
        self::assertSame('sponsored noopener noreferrer', $ext->getLinkAttribute('rel'));
        self::assertCount(1, $ext->getChildren());
        self::assertNull($root->getChild('hidden_item'));
    }

    public function testProviderThrowsOnUnknownMenu(): void
    {
        if (!class_exists(MenuFactory::class)) {
            self::markTestSkipped('knplabs/knp-menu is not installed.');
        }

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );

        $provider = new LiveUXKnpMenuProvider(
            new KnpMenuFactoryBridge(new MenuFactory(), $manager),
            $manager,
        );

        $this->expectException(\InvalidArgumentException::class);
        $provider->get('liveux:unknown');
    }
}
