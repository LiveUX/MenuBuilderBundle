<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Twig;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Twig\MenuBuilderExtension;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class MenuBuilderExtensionTest extends TestCase
{
    public function testExternalUrlWithMatchingPathIsNeverMarkedActive(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://mysite.com/'));

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );
        $ext = new MenuBuilderExtension($manager, $requestStack);

        $localHome = new MenuItemNode(id: 'local', type: 'custom', label: 'Home', url: '/');
        $externalHome = new MenuItemNode(id: 'ext', type: 'custom', label: 'Partner', url: 'https://external.example.com/');

        self::assertTrue($ext->isNodeActive($localHome));
        self::assertFalse($ext->isNodeActive($externalHome));
    }

    public function testPercentEncodedUtf8TurkishSlugMatchesDecodedPathAndIgnoresMailto(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://mysite.com/kategori/ürünler'));

        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(),
        );
        $ext = new MenuBuilderExtension($manager, $requestStack);

        $encodedNode = new MenuItemNode(id: 'tr1', type: 'custom', label: 'Ürünler', url: '/kategori/%C3%BCr%C3%BCnler/');
        $mailtoNode = new MenuItemNode(id: 'm1', type: 'custom', label: 'Mail', url: 'mailto:info@mysite.com');

        self::assertTrue($ext->isNodeActive($encodedNode));
        self::assertFalse($ext->isNodeActive($mailtoNode));
    }
}
