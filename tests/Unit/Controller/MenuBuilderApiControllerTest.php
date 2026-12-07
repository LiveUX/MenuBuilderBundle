<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Controller;

use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class MenuBuilderApiControllerTest extends TestCase
{
    private function createController(int $configuredMaxDepth = 2, string $editorRole = ''): MenuBuilderApiController
    {
        $checker = new MenuSecurityChecker(null, $editorRole);
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: $checker,
        );

        return new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry(),
            securityChecker: $checker,
            csrfTokenManager: null,
            configuredMaxDepth: $configuredMaxDepth,
        );
    }

    public function testSaveFailsClosedWhenRoleConfiguredWithoutSecurityBundle(): void
    {
        $controller = $this->createController(configuredMaxDepth: 4, editorRole: 'ROLE_ADMIN');
        $request = Request::create('/save', 'POST', content: '{"code":"main","items":[]}');
        $request->headers->set('Content-Type', 'application/json');

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    public function testSaveRejectsOversizedPayload(): void
    {
        $controller = $this->createController();
        $hugeBody = str_repeat('a', 530000);
        $request = Request::create('/save', 'POST', content: $hugeBody);
        $request->headers->set('Content-Type', 'application/json');

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
    }

    public function testSaveEnforcesServerConfiguredMaxDepthCeiling(): void
    {
        $controller = $this->createController(configuredMaxDepth: 1);
        $payload = json_encode([
            'code' => 'main',
            'maxDepth' => 99, // Client attempts to bypass depth ceiling
            'items' => [
                [
                    'id' => 'a',
                    'type' => 'custom',
                    'label' => 'Root',
                    'url' => '/',
                    'children' => [
                        ['id' => 'b', 'type' => 'custom', 'label' => 'Child', 'url' => '/child'],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $request = Request::create('/save', 'POST', content: $payload);
        $request->headers->set('Content-Type', 'application/json');
        $response = $controller->save($request);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testSaveRejectsNonJsonContentType(): void
    {
        $controller = $this->createController();
        $request = Request::create('/save', 'POST', content: 'code=main');
        $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $response->getStatusCode());
    }

    public function testSaveRejectsEmptyContentTypeHeader(): void
    {
        $controller = $this->createController();
        $request = Request::create('/save', 'POST', content: '{"code":"main","items":[]}');
        $request->headers->remove('Content-Type');

        $response = $controller->save($request);

        self::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $response->getStatusCode());
    }
}
