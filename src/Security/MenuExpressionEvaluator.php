<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Security;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sandboxed Symfony ExpressionLanguage evaluator for advanced menu item visibility rules.
 *
 * Security hardening:
 * - Strict AST allowlist: blocks built-in `constant()`, `enum()`, `GetAttrNode` (arbitrary
 *   property/method calls), unknown functions, `matches` (ReDoS), and `..` (`range()` OOM DoS).
 * - Only exposes scalar context variables (`locale`, `path`, `host`, `authenticated`, `user`)
 *   and safe functions (`is_granted`, `is_authenticated`, `is_guest`).
 * - Disables ExpressionLanguage's unbounded internal ArrayAdapter (using NullAdapter) and bounds
 *   our own parsed cache + implements ResetInterface for worker runtimes (FrankenPHP/RoadRunner).
 * - Catches AuthenticationCredentialsNotFoundException on stateless / error pages (fails closed).
 */
final class MenuExpressionEvaluator implements ResetInterface
{
    private const int MAX_AST_NODES = 64;
    private const int MAX_PARSED_CACHE = 200;

    /** @var list<string> */
    private const array EXPOSED_VARIABLES = ['locale', 'path', 'host', 'authenticated', 'user'];

    /** @var array<string, int> function name => exact expected argument count */
    private const array ALLOWED_FUNCTIONS = [
        'is_granted' => 1,
        'is_authenticated' => 0,
        'is_guest' => 0,
    ];

    /** @var array<string, bool> */
    private const array ALLOWED_BINARY_OPERATORS = [
        'or' => true,
        '||' => true,
        'xor' => true,
        'and' => true,
        '&&' => true,
        '==' => true,
        '===' => true,
        '!=' => true,
        '!==' => true,
        '<' => true,
        '>' => true,
        '<=' => true,
        '>=' => true,
        'in' => true,
        'not in' => true,
        'contains' => true,
        'starts with' => true,
        'ends with' => true,
    ];

    /** @var array<string, bool> */
    private const array ALLOWED_UNARY_OPERATORS = [
        '!' => true,
        'not' => true,
    ];

    /** @var array<string, bool> */
    private const array ALLOWED_AST_CLASSES = [
        'Symfony\\Component\\ExpressionLanguage\\Node\\Node' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\ConstantNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\NameNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\BinaryNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\UnaryNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\ConditionalNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\ArrayNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\ArgumentsNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\FunctionNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\NullCoalesceNode' => true,
        'Symfony\\Component\\ExpressionLanguage\\Node\\NullCoalescedNameNode' => true,
    ];

    private ?ExpressionLanguage $language = null;

    /** @var array<string, ParsedExpression> */
    private array $parsedCache = [];

    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authorizationChecker = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return class_exists(ExpressionLanguage::class);
    }

    public function reset(): void
    {
        $this->parsedCache = [];
        if (!class_exists(NullAdapter::class)) {
            $this->language = null;
        }
    }

    /**
     * Validates expression syntax and enforces the strict AST sandbox allowlist (used at save-time).
     */
    public function validateExpression(string $expression): void
    {
        $trimmed = trim($expression);
        if ($trimmed === '' || !$this->isAvailable()) {
            return;
        }

        try {
            $this->parseAndValidate($trimmed);
        } catch (InvalidMenuTreeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new InvalidMenuTreeException(sprintf('Invalid visibilityExpression syntax: %s', $e->getMessage()), 0, $e);
        }
    }

    public function evaluate(string $expression): bool
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            return true;
        }

        if (!$this->isAvailable()) {
            return false;
        }

        $request = $this->requestStack?->getCurrentRequest();
        $authenticated = $this->safeIsGranted('IS_AUTHENTICATED_REMEMBERED');

        $token = $this->tokenStorage?->getToken();
        $userId = $token !== null && $token->getUser() !== null ? $token->getUserIdentifier() : null;

        $host = '';
        if ($request !== null) {
            try {
                $host = $request->getHost();
            } catch (SuspiciousOperationException) {
                $host = '';
            }
        }

        try {
            $parsed = $this->parseAndValidate($trimmed);

            return (bool) $this->getExpressionLanguage()->evaluate($parsed, [
                'locale' => $request !== null ? $request->getLocale() : '',
                'path' => $request !== null ? $request->getPathInfo() : '',
                'host' => $host,
                'authenticated' => $authenticated,
                'user' => $userId,
            ]);
        } catch (\Throwable) {
            // Fail closed on syntax, sandbox, or runtime errors so broken expressions never leak restricted items.
            return false;
        }
    }

    private function parseAndValidate(string $trimmed): ParsedExpression
    {
        if (preg_match('//u', $trimmed) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidMenuTreeException('visibilityExpression contains malformed UTF-8 or invalid control characters.');
        }

        if (mb_strlen($trimmed, 'UTF-8') > 255) {
            throw new InvalidMenuTreeException('visibilityExpression exceeds maximum length of 255 characters.');
        }

        if (isset($this->parsedCache[$trimmed])) {
            return $this->parsedCache[$trimmed];
        }

        $parsed = $this->getExpressionLanguage()->parse($trimmed, self::EXPOSED_VARIABLES);
        $astCount = 0;
        $this->assertSafeAstNode($parsed->getNodes(), $astCount);

        if (count($this->parsedCache) >= self::MAX_PARSED_CACHE) {
            unset($this->parsedCache[array_key_first($this->parsedCache)]);
        }

        return $this->parsedCache[$trimmed] = $parsed;
    }

    private function assertSafeAstNode(Node $node, int &$astCount): void
    {
        ++$astCount;
        if ($astCount > self::MAX_AST_NODES) {
            throw new InvalidMenuTreeException(sprintf('visibilityExpression exceeds maximum complexity (%d AST nodes).', self::MAX_AST_NODES));
        }

        $class = $node::class;
        if (!isset(self::ALLOWED_AST_CLASSES[$class])) {
            throw new InvalidMenuTreeException(sprintf('Disallowed construct "%s" in visibilityExpression.', basename(str_replace('\\', '/', $class))));
        }

        if ($class === 'Symfony\\Component\\ExpressionLanguage\\Node\\BinaryNode') {
            $operator = is_string($node->attributes['operator'] ?? null) ? $node->attributes['operator'] : '';
            if (!isset(self::ALLOWED_BINARY_OPERATORS[$operator])) {
                throw new InvalidMenuTreeException(sprintf('The "%s" operator is disallowed in visibilityExpression.', $operator));
            }
        }

        if ($class === 'Symfony\\Component\\ExpressionLanguage\\Node\\UnaryNode') {
            $operator = is_string($node->attributes['operator'] ?? null) ? $node->attributes['operator'] : '';
            if (!isset(self::ALLOWED_UNARY_OPERATORS[$operator])) {
                throw new InvalidMenuTreeException(sprintf('The unary "%s" operator is disallowed in visibilityExpression.', $operator));
            }
        }

        if ($class === 'Symfony\\Component\\ExpressionLanguage\\Node\\FunctionNode') {
            $fnName = is_string($node->attributes['name'] ?? null) ? $node->attributes['name'] : '';
            if (!isset(self::ALLOWED_FUNCTIONS[$fnName])) {
                throw new InvalidMenuTreeException(sprintf('Disallowed function "%s()" in visibilityExpression.', $fnName));
            }
            $argsNode = $node->nodes['arguments'] ?? null;
            $argCount = $argsNode instanceof Node ? count($argsNode->nodes) : 0;
            $expectedArgs = self::ALLOWED_FUNCTIONS[$fnName];
            if ($argCount !== $expectedArgs) {
                throw new InvalidMenuTreeException(sprintf('Function "%s()" expects %d argument(s), %d given in visibilityExpression.', $fnName, $expectedArgs, $argCount));
            }
        }

        foreach ($node->nodes as $child) {
            if ($child instanceof Node) {
                $this->assertSafeAstNode($child, $astCount);
            }
        }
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

    private function getExpressionLanguage(): ExpressionLanguage
    {
        if ($this->language !== null) {
            return $this->language;
        }

        $el = new ExpressionLanguage(class_exists(NullAdapter::class) ? new NullAdapter() : null);

        // Defense-in-depth: neuter Symfony built-in functions even behind the AST allowlist.
        foreach (['constant', 'enum', 'min', 'max'] as $blockedFn) {
            $el->register(
                $blockedFn,
                static fn (): string => 'false',
                static function () use ($blockedFn): never {
                    throw new \LogicException(sprintf('Function "%s()" is disabled in menu visibility expressions.', $blockedFn));
                },
            );
        }

        $el->register(
            'is_granted',
            static fn (): string => 'false',
            function (array $vars, mixed $role): bool {
                if (!is_string($role) || trim($role) === '') {
                    return false;
                }

                return $this->safeIsGranted($role);
            },
        );

        $el->register(
            'is_authenticated',
            static fn (): string => 'false',
            static fn (array $vars): bool => (bool) ($vars['authenticated'] ?? false),
        );

        $el->register(
            'is_guest',
            static fn (): string => 'false',
            function (array $vars): bool {
                // Fail closed when AuthorizationChecker is unavailable, matching MenuSecurityChecker::matchesRoles(['IS_GUEST']).
                if ($this->authorizationChecker === null) {
                    return false;
                }

                return !((bool) ($vars['authenticated'] ?? false));
            },
        );

        return $this->language = $el;
    }
}
