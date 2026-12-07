<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tests\Unit\Security;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class MenuSecurityCheckerTest extends TestCase
{
    public function testFailsClosedWhenAuthorizationCheckerIsNullAndRoleIsRequired(): void
    {
        $checker = new MenuSecurityChecker(null, 'ROLE_ADMIN');

        self::assertFalse($checker->canEdit());

        $publicNode = new MenuItemNode(id: 'pub', type: 'custom', label: 'Public', url: '/');
        $vipNode = new MenuItemNode(id: 'vip', type: 'custom', label: 'VIP', url: '/vip', roles: ['ROLE_VIP']);

        self::assertTrue($checker->canViewNode($publicNode));
        self::assertFalse($checker->canViewNode($vipNode));
    }

    public function testAllowsEditWhenEditorRoleExplicitlyEmpty(): void
    {
        $checker = new MenuSecurityChecker(null, '');

        self::assertTrue($checker->canEdit());
    }

    public function testDelegatesToAuthorizationCheckerWhenPresent(): void
    {
        $auth = $this->createStub(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $attribute === 'ROLE_VIP',
        );

        $checker = new MenuSecurityChecker($auth, 'ROLE_ADMIN');
        self::assertFalse($checker->canEdit());

        $vipNode = new MenuItemNode(id: 'vip', type: 'custom', label: 'VIP', url: '/vip', roles: ['ROLE_USER', 'ROLE_VIP']);
        self::assertTrue($checker->canViewNode($vipNode));
    }
}
