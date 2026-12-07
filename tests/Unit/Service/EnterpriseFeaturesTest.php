<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Service;

use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\DataCollector\MenuDataCollector;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Exception\MenuVersionConflictException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Profiler\MenuProfilerRecorder;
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class EnterpriseFeaturesTest extends TestCase
{
    public function testScheduledVisibilityAndGuestRoleAreEvaluatedAtRuntime(): void
    {
        $guestAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $guestAuth->method('isGranted')->willReturn(false);

        $loggedInAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $loggedInAuth->method('isGranted')->willReturnCallback(
            static fn (mixed $role): bool => $role === 'IS_AUTHENTICATED_REMEMBERED' || $role === 'IS_AUTHENTICATED_FULLY',
        );

        $guestChecker = new MenuSecurityChecker($guestAuth);
        $userChecker = new MenuSecurityChecker($loggedInAuth);
        $now = new \DateTimeImmutable('2026-06-15 12:00:00');

        $activeScheduled = new MenuItemNode(
            id: 's1',
            type: 'custom',
            label: 'Summer Sale',
            url: '/sale',
            visibleFrom: '2026-06-01T00:00',
            visibleUntil: '2026-06-30T23:59',
        );
        $expiredScheduled = new MenuItemNode(
            id: 's2',
            type: 'custom',
            label: 'Past Sale',
            url: '/past',
            visibleUntil: '2026-05-01T00:00',
        );
        $guestOnly = new MenuItemNode(
            id: 'g1',
            type: 'custom',
            label: 'Login',
            url: '/login',
            roles: ['IS_GUEST'],
        );

        self::assertTrue($guestChecker->canViewNode($activeScheduled, $now));
        self::assertFalse($guestChecker->canViewNode($expiredScheduled, $now));
        self::assertTrue($guestChecker->canViewNode($guestOnly, $now));
        self::assertFalse($userChecker->canViewNode($guestOnly, $now));
    }

    public function testValidatorRejectsReversedScheduleDates(): void
    {
        $validator = new TreeValidator();
        $invalidNode = new MenuItemNode(
            id: 'bad_sched',
            type: 'custom',
            label: 'Promo',
            url: '/promo',
            visibleFrom: '2026-08-10T10:00',
            visibleUntil: '2026-08-01T10:00',
        );

        $this->expectException(InvalidMenuTreeException::class);
        $validator->validate([$invalidNode]);
    }

    public function testOptimisticLockingAndRevisionsSnapshotOnSave(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $v1 = $manager->saveRawTree('main', [
            ['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
        ]);

        $v2 = $manager->saveRawTree(
            code: 'main',
            rawItems: [
                ['id' => 'i1', 'type' => 'custom', 'label' => 'Home', 'url' => '/'],
                ['id' => 'i2', 'type' => 'custom', 'label' => 'About', 'url' => '/about'],
            ],
            expectedVersion: $v1->getVersionHash(),
        );

        $revisions = $manager->getRevisions('main');
        self::assertCount(1, $revisions);
        self::assertSame(1, $revisions[0]['itemCount']);

        try {
            $manager->saveRawTree(
                code: 'main',
                rawItems: [['id' => 'i3', 'type' => 'custom', 'label' => 'Stale', 'url' => '/stale']],
                expectedVersion: $v1->getVersionHash(),
            );
            self::fail('Expected MenuVersionConflictException');
        } catch (MenuVersionConflictException $e) {
            self::assertSame($v2->getVersionHash(), $e->currentVersion);
        }

        // Force overwrite succeeds cleanly.
        $forced = $manager->saveRawTree(
            code: 'main',
            rawItems: [['id' => 'i3', 'type' => 'custom', 'label' => 'Forced', 'url' => '/forced']],
            expectedVersion: $v1->getVersionHash(),
            forceOverwrite: true,
        );
        self::assertCount(1, $forced->items);
        self::assertCount(2, $manager->getRevisions('main'));
    }

    public function testApiReturns409OnVersionConflictAndServesRevisions(): void
    {
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
        );
        $v1 = $manager->saveRawTree('main', [['id' => 'a', 'type' => 'custom', 'label' => 'A', 'url' => '/a']]);
        $manager->saveRawTree('main', [['id' => 'b', 'type' => 'custom', 'label' => 'B', 'url' => '/b']]);

        $controller = new MenuBuilderApiController(
            menuManager: $manager,
            sourceRegistry: new MenuSourceRegistry([]),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $conflictReq = Request::create('/save', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'code' => 'main',
            'expectedVersion' => $v1->getVersionHash(),
            'items' => [['id' => 'c', 'type' => 'custom', 'label' => 'C', 'url' => '/c']],
        ], \JSON_THROW_ON_ERROR));

        $conflictRes = $controller->save($conflictReq);
        self::assertSame(Response::HTTP_CONFLICT, $conflictRes->getStatusCode());

        $revRes = $controller->revisions('main', Request::create('/revisions/main', 'GET'));
        self::assertSame(Response::HTTP_OK, $revRes->getStatusCode());
        $decoded = json_decode((string) $revRes->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['revisions']);
        self::assertCount(1, $decoded['revisions']);
    }

    public function testBrokenNodeDetectorIdentifiesMissingEntities(): void
    {
        $source = new class implements MenuSourceInterface {
            public function getKey(): string
            {
                return 'product';
            }

            public function getLabel(): string
            {
                return 'Products';
            }

            public function getBadgeColor(): string
            {
                return '#10b981';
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
                return $entityId === '10'
                    ? new MenuSourceItem('10', 'Active Product', '/p/10')
                    : null;
            }
        };

        $resolver = new SourceEntityUrlResolver(new MenuSourceRegistry([$source]));
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([$resolver]),
            securityChecker: new MenuSecurityChecker(null, ''),
        );

        $nodes = [
            new MenuItemNode(id: 'ok', type: 'product', label: 'Good', entityId: '10', url: '/p/10'),
            new MenuItemNode(id: 'dead', type: 'product', label: 'Deleted', entityId: '999', url: '/p/999'),
        ];

        self::assertSame(['dead'], $manager->findBrokenNodeIds($nodes));
    }

    public function testBreadcrumbTrailJsonLdAndProfilerCollector(): void
    {
        $recorder = new MenuProfilerRecorder();
        $manager = new MenuManager(
            storage: new InMemoryMenuStorage(),
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver(),
            securityChecker: new MenuSecurityChecker(null, ''),
            profilerRecorder: $recorder,
        );

        $manager->saveRawTree('main', [
            [
                'id' => 'cat1',
                'type' => 'custom',
                'label' => 'Katalog',
                'url' => '/katalog',
                'children' => [
                    ['id' => 'sub1', 'type' => 'custom', 'label' => 'Termoslar', 'url' => '/katalog/termoslar'],
                ],
            ],
        ]);

        $requestStack = new RequestStack();
        $request = Request::create('https://shop.example.com/katalog/termoslar');
        $requestStack->push($request);

        $ext = new MenuBuilderExtension($manager, $requestStack);
        $trail = $ext->getBreadcrumb('main');

        self::assertCount(2, $trail);
        self::assertSame('Katalog', $trail[0]->label);
        self::assertSame('Termoslar', $trail[1]->label);

        $jsonLd = $ext->renderBreadcrumbJsonLd('main');
        self::assertStringContainsString('BreadcrumbList', $jsonLd);
        self::assertStringContainsString('https://shop.example.com/katalog/termoslar', $jsonLd);

        $collector = new MenuDataCollector($recorder);
        $collector->collect($request, new Response());

        self::assertSame('liveux_menu_builder', $collector->getName());
        // Per-request memoization in MenuBuilderExtension resolves 'main' once across getBreadcrumb + renderBreadcrumbJsonLd.
        self::assertSame(1, $collector->getMenuCount());
        self::assertSame(2, $collector->getTotalItems());
    }
}
