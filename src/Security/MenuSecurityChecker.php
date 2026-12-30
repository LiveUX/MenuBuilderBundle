<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Security;

use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

final readonly class MenuSecurityChecker
{
    public function __construct(
        private ?AuthorizationCheckerInterface $authorizationChecker = null,
        private string $editorRole = 'ROLE_ADMIN',
        private ?TokenStorageInterface $tokenStorage = null,
        private ?MenuExpressionEvaluator $expressionEvaluator = null,
    ) {
    }

    public function getCurrentUserIdentifier(): ?string
    {
        $token = $this->tokenStorage?->getToken();
        if ($token === null || $token->getUser() === null) {
            return null;
        }

        $identifier = trim($token->getUserIdentifier());

        return $identifier !== '' ? $identifier : null;
    }

    /**
     * Returns a lightweight fingerprint of the current authentication token so per-request
     * Twig memoization immediately invalidates on in-request login, logout, or impersonation.
     */
    public function getCacheContextKey(): string
    {
        $token = $this->tokenStorage?->getToken();
        if ($token === null) {
            return 'anon';
        }

        $userState = $token->getUser() !== null ? 'u' : 'g';

        return $token::class . "\0" . spl_object_id($token) . "\0" . $userState . "\0" . $token->getUserIdentifier() . "\0" . implode("\0", $token->getRoleNames());
    }

    /**
     * Returns a cross-request stable fingerprint of the current authentication token (without
     * per-instance spl_object_id) suitable for HTTP ETag and ESI fragment caching.
     */
    public function getStableCacheContextKey(): string
    {
        $token = $this->tokenStorage?->getToken();
        if ($token === null) {
            return 'anon';
        }

        $userState = $token->getUser() !== null ? 'u' : 'g';
        $roles = $token->getRoleNames();
        sort($roles);

        return $token::class . "\0" . $userState . "\0" . $token->getUserIdentifier() . "\0" . implode("\0", $roles);
    }

    public function isExpressionLanguageAvailable(): bool
    {
        return $this->expressionEvaluator !== null && $this->expressionEvaluator->isAvailable();
    }

    public function validateVisibilityExpression(string $expression): void
    {
        if ($this->expressionEvaluator !== null && $this->expressionEvaluator->isAvailable()) {
            $this->expressionEvaluator->validateExpression($expression);
        }
    }

    public function isRestricted(): bool
    {
        return $this->editorRole !== '';
    }

    public function hasAuthorizationChecker(): bool
    {
        return $this->authorizationChecker !== null;
    }

    public function canEdit(): bool
    {
        // Only allow unrestricted editing when editor_role is explicitly configured as empty string ('').
        if ($this->editorRole === '') {
            return true;
        }

        return $this->safeIsGranted($this->editorRole);
    }

    public function canViewNode(MenuItemNode $node, ?\DateTimeImmutable $now = null): bool
    {
        if (!$node->visible) {
            return false;
        }

        if (!$this->isWithinSchedule($node, $now ?? new \DateTimeImmutable())) {
            return false;
        }

        if (!$this->matchesRoles($node)) {
            return false;
        }

        if ($node->visibilityExpression !== null && $node->visibilityExpression !== '') {
            if ($this->expressionEvaluator === null) {
                return false;
            }

            return $this->expressionEvaluator->evaluate($node->visibilityExpression);
        }

        return true;
    }

    private function matchesRoles(MenuItemNode $node): bool
    {
        if ($node->roles === []) {
            return true;
        }

        // Fail closed when node requires specific roles but AuthorizationChecker is absent.
        if ($this->authorizationChecker === null) {
            return false;
        }

        foreach ($node->roles as $role) {
            if ($role === 'IS_GUEST') {
                if (!$this->safeIsGranted('IS_AUTHENTICATED_REMEMBERED')) {
                    return true;
                }

                continue;
            }

            if ($this->safeIsGranted($role)) {
                return true;
            }
        }

        return false;
    }

    private function safeIsGranted(string $attribute): bool
    {
        if ($this->authorizationChecker === null) {
            return false;
        }

        try {
            return $this->authorizationChecker->isGranted($attribute);
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        }
    }

    public function isNodeWithinSchedule(MenuItemNode $node, ?\DateTimeImmutable $now = null): bool
    {
        return $this->isWithinSchedule($node, $now ?? new \DateTimeImmutable());
    }

    private function isWithinSchedule(MenuItemNode $node, \DateTimeImmutable $now): bool
    {
        if ($node->visibleFrom !== null && trim($node->visibleFrom) !== '') {
            $from = $this->parseScheduleBoundary($node->visibleFrom, false);
            if ($from === null || $now < $from) {
                return false;
            }
        }

        if ($node->visibleUntil !== null && trim($node->visibleUntil) !== '') {
            $until = $this->parseScheduleBoundary($node->visibleUntil, true);
            if ($until === null || $now > $until) {
                return false;
            }
        }

        return true;
    }

    private function parseScheduleBoundary(string $raw, bool $endOfDayIfDateOnly): ?\DateTimeImmutable
    {
        $trimmed = trim($raw);
        if (
            $trimmed === ''
            || preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(?:Z|[+-](\d{2}):(\d{2}))?)?\z/', $trimmed, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            return null;
        }

        if (
            (($m[4] ?? '') !== '' && ((int) $m[4] > 23 || (int) ($m[5] ?? 0) > 59 || (($m[6] ?? '') !== '' && (int) $m[6] > 59)))
            || (($m[7] ?? '') !== '' && ((int) $m[7] > 23 || (int) ($m[8] ?? 0) > 59))
        ) {
            return null;
        }

        if ($endOfDayIfDateOnly && ($m[4] ?? '') === '') {
            $trimmed .= ' 23:59:59.999999';
        }

        try {
            return new \DateTimeImmutable($trimmed);
        } catch (\Throwable) {
            return null;
        }
    }
}
