<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Url;

use LiveUX\MenuBuilderBundle\Contract\UrlResolverInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;

final class RouteUrlResolver implements UrlResolverInterface, ResetInterface
{
    public const array DEFAULT_EXCLUDE_PATTERNS = ['/^_/', '/^panel_/', '/^admin_/', '/^api_/', '/^liveux_/', '/^ux_/'];

    /** @var list<string> */
    private readonly array $includePatterns;

    /** @var list<string> */
    private readonly array $excludePatterns;

    private readonly ?RouterInterface $router;

    /** @var array<string, bool> */
    private array $routeEligibilityCache = [];

    /**
     * @param list<string> $includePatterns
     * @param list<string> $excludePatterns
     */
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        array $includePatterns = [],
        array $excludePatterns = self::DEFAULT_EXCLUDE_PATTERNS,
        ?RouterInterface $router = null,
    ) {
        $this->includePatterns = array_values(array_filter($includePatterns, static fn (string $p): bool => trim($p) !== ''));
        $this->excludePatterns = array_values(array_filter($excludePatterns, static fn (string $p): bool => trim($p) !== ''));
        $this->router = $router ?? ($urlGenerator instanceof RouterInterface ? $urlGenerator : null);
    }

    public function reset(): void
    {
        $this->routeEligibilityCache = [];
    }

    public function supports(MenuItemNode $node): bool
    {
        return $node->route !== null && $node->route !== '';
    }

    public function resolve(MenuItemNode $node): ?string
    {
        if ($node->route === null || $node->route === '') {
            return null;
        }

        $effectiveLocale = $this->resolveEffectiveRouteLocale($node->routeParams);
        $cacheKey = $effectiveLocale !== '' ? ($node->route . "\0" . $effectiveLocale) : $node->route;

        if (($this->routeEligibilityCache[$cacheKey] ?? null) === false) {
            return null;
        }

        if (!array_key_exists($cacheKey, $this->routeEligibilityCache) && !$this->matchesPatterns($node->route)) {
            $this->routeEligibilityCache[$cacheKey] = false;

            return null;
        }

        try {
            $url = $this->urlGenerator->generate($node->route, $node->routeParams);
        } catch (ExceptionInterface) {
            return null;
        }

        if (!$this->isGetMethodAllowed($node->route, $effectiveLocale, $cacheKey)) {
            return null;
        }

        return $url;
    }

    /**
     * Returns a RequestContext cache-key fingerprint and whether the current routing context
     * is safe to write into shared PSR-6 caches (skipping front-controller .php URLs and malformed hosts).
     *
     * @return array{key: string, cacheable: bool}
     */
    public function getCacheContextState(): array
    {
        return self::buildContextState($this->urlGenerator->getContext());
    }

    /**
     * Shared bounded RequestContext state fingerprint used by both RouteUrlResolver and RouteMenuSource.
     *
     * @return array{key: string, cacheable: bool}
     */
    public static function buildContextState(RequestContext $ctx): array
    {
        $scheme = strtolower($ctx->getScheme());
        $host = strtolower($ctx->getHost());
        $baseUrl = $ctx->getBaseUrl();

        $params = $ctx->getParameters();
        ksort($params);
        $paramsCacheable = count($params) <= 16;
        $paramParts = [];
        $paramBytes = 0;
        foreach ($params as $pKey => $pVal) {
            $paramParts[] = self::encodeContextParameter($pKey, $pVal, $paramsCacheable, $paramBytes);
        }

        $key = $scheme . "\0" . $host . "\0" . $ctx->getHttpPort() . "\0" . $ctx->getHttpsPort() . "\0" . $baseUrl
            . ($paramParts !== [] ? "\0" . implode(';', $paramParts) : '');

        $hasScriptSegment = preg_match('/\.php(?:\/|\z)/i', $baseUrl) === 1;
        $hasSuspiciousBaseUrl = $baseUrl !== '' && (preg_match('/[\x00-\x1F\x7F\\\\]/', $baseUrl) === 1 || str_contains($baseUrl, '..'));
        $hasSuspiciousHost = $host !== '' && preg_match('/^[a-z0-9.\-:\[\]]+\z/i', $host) !== 1;

        return [
            'key' => $key,
            'cacheable' => !$hasScriptSegment && !$hasSuspiciousBaseUrl && !$hasSuspiciousHost && $paramsCacheable,
        ];
    }

    private function isGetMethodAllowed(string $name, string $effectiveLocale, string $cacheKey): bool
    {
        if (array_key_exists($cacheKey, $this->routeEligibilityCache)) {
            return $this->routeEligibilityCache[$cacheKey];
        }

        if ($this->router !== null) {
            $route = $this->resolveRouteFromCollection($this->router->getRouteCollection(), $name, $effectiveLocale);
            if ($route instanceof Route) {
                $methods = $route->getMethods();
                if ($methods !== [] && !in_array('GET', $methods, true)) {
                    return $this->routeEligibilityCache[$cacheKey] = false;
                }
            }
        }

        return $this->routeEligibilityCache[$cacheKey] = true;
    }

    /**
     * @param array<string, mixed> $routeParams
     */
    private function resolveEffectiveRouteLocale(array $routeParams): string
    {
        $paramLocale = $routeParams['_locale'] ?? null;
        if (is_string($paramLocale) && trim($paramLocale) !== '') {
            return trim($paramLocale);
        }

        $ctxLocale = $this->urlGenerator->getContext()->getParameter('_locale');

        return is_string($ctxLocale) && trim($ctxLocale) !== '' ? trim($ctxLocale) : '';
    }

    private function resolveRouteFromCollection(?RouteCollection $collection, string $name, string $locale): ?Route
    {
        if ($collection === null) {
            return null;
        }

        if ($locale !== '') {
            $candidateLocale = $locale;
            while ($candidateLocale !== '') {
                $localized = $collection->get($name . '.' . $candidateLocale);
                if ($localized instanceof Route && $localized->getDefault('_canonical_route') === $name) {
                    return $localized;
                }
                $sepPos = strpos($candidateLocale, '_');
                if ($sepPos === false) {
                    break;
                }
                $candidateLocale = substr($candidateLocale, 0, $sepPos);
            }
        }

        $direct = $collection->get($name);
        if ($direct instanceof Route) {
            return $direct;
        }

        $prefix = $name . '.';
        foreach ($collection->all() as $routeName => $candidate) {
            if (str_starts_with((string) $routeName, $prefix) && $candidate->getDefault('_canonical_route') === $name) {
                return $candidate;
            }
        }

        return null;
    }

    private function matchesPatterns(string $name): bool
    {
        foreach ($this->excludePatterns as $pattern) {
            if (@preg_match($pattern, $name) === 1) {
                return false;
            }
        }

        if ($this->includePatterns !== []) {
            foreach ($this->includePatterns as $pattern) {
                if (@preg_match($pattern, $name) === 1) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    private static function encodeContextParameter(int|string $key, mixed $val, bool &$cacheable, int &$bytes): string
    {
        $keyStr = (string) $key;
        if (!is_string($key) || $key === '' || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            $cacheable = false;
        }

        if ($val === null) {
            $type = 'null';
            $serialized = '';
        } elseif (is_bool($val)) {
            $type = 'bool';
            $serialized = $val ? '1' : '0';
        } elseif (is_int($val)) {
            $type = 'int';
            $serialized = (string) $val;
        } elseif (is_float($val)) {
            $type = 'float';
            $serialized = (string) $val;
        } elseif (is_string($val)) {
            $type = 'str';
            $serialized = $val;
            if (preg_match('/[\x00-\x1F\x7F]/', $val) === 1) {
                $cacheable = false;
            }
        } elseif ($val instanceof \Stringable) {
            try {
                $type = 'stringable';
                $serialized = (string) $val;
            } catch (\Throwable) {
                $type = 'obj';
                $serialized = get_debug_type($val) . ':' . spl_object_id($val);
            }
            $cacheable = false;
        } elseif (is_object($val)) {
            $type = 'obj';
            $serialized = get_debug_type($val) . ':' . spl_object_id($val);
            $cacheable = false;
        } elseif (is_resource($val)) {
            $type = 'resource';
            $serialized = get_resource_type($val) . ':' . get_resource_id($val);
            $cacheable = false;
        } else {
            $type = get_debug_type($val);
            try {
                $serialized = hash('sha256', serialize($val));
            } catch (\Throwable) {
                $encoded = json_encode(self::normalizeUnserializableValue($val), \JSON_PARTIAL_OUTPUT_ON_ERROR);
                $serialized = hash('sha256', is_string($encoded) ? $encoded : $type);
            }
            $cacheable = false;
        }

        $bytes += \strlen($keyStr) + \strlen($serialized);
        if ($bytes > 512) {
            $cacheable = false;
        }

        return sprintf('%s:%d:%s=%s:%d:%s', is_int($key) ? 'i' : 's', \strlen($keyStr), $keyStr, $type, \strlen($serialized), $serialized);
    }

    private static function normalizeUnserializableValue(mixed $val, int $depth = 0): mixed
    {
        if ($depth >= 8) {
            return '__max_depth__';
        }
        if ($val === null || is_scalar($val)) {
            return $val;
        }
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $item) {
                $out[$k] = self::normalizeUnserializableValue($item, $depth + 1);
            }

            return $out;
        }
        if (is_object($val)) {
            return get_debug_type($val) . ':' . spl_object_id($val);
        }
        if (is_resource($val)) {
            return 'resource:' . get_resource_id($val);
        }

        return get_debug_type($val);
    }
}
