<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Twig;

use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\Components\MenuBuilderComponent;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class MenuBuilderComponentTest extends TestCase
{
    public function testEffectiveSkinAndRevisionsUrlAndBrokenNodeIds(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/_liveux/menu-builder/revisions/main?locale=tr');

        $component = new MenuBuilderComponent(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry([]),
            serializer: new TreeSerializer(),
            urlGenerator: $urlGenerator,
        );

        $menu = $manager->getOrCreateMenu('main', 'Main', 4, 'tr');

        self::assertSame('modern', $component->getEffectiveSkin());
        self::assertSame([], $component->getBrokenNodeIds($menu));
        self::assertSame('/_liveux/menu-builder/revisions/main?locale=tr', $component->getRevisionsUrl($menu));
    }
}
