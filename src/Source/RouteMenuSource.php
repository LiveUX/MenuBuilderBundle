<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Source;

use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Built-in menu source that exposes parameterless GET application routes from Symfony's Router,
 * letting editors pick static pages (/contact, /about, etc.) without manually typing URLs.
 */
final class RouteMenuSource implements MenuSourceInterface, ResetInterface
{
    public const string KEY = 'app_route';

    /** @var list<MenuSourceItem>|null */
    private ?array $cachedItems = null;

    /** @var array<string, MenuSourceItem>|null */
    private ?array $cachedItemsByKey = null;

    /** @var array<string, MenuSourceItem|null> */
    private array $resolvedItemCache = [];

    private ?string $cachedContextFingerprint = null;

    private readonly string $badgeColor;

    /** @var list<string> */
    private readonly array $includePatterns;

    /** @var list<string> */
    private readonly array $excludePatterns;

    /**
     * @param list<string> $includePatterns Regex patterns; when non-empty, only matching routes are included
     * @param list<string> $excludePatterns Regex patterns excluded from the route list
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly string $label = 'Application Routes',
        string $badgeColor = '#0ea5e9',
        array $includePatterns = [],
        array $excludePatterns = ['/^_/', '/^panel_/', '/^admin_/', '/^api_/', '/^liveux_/', '/^ux_/'],
    ) {
        $trimmedColor = trim($badgeColor);
        $this->badgeColor = preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', $trimmedColor) === 1
            ? $trimmedColor
            : '#0ea5e9';
        $this->includePatterns = array_values(array_filter($includePatterns, static fn (string $p): bool => trim($p) !== ''));
        $this->excludePatterns = array_values(array_filter($excludePatterns, static fn (string $p): bool => trim($p) !== ''));
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getBadgeColor(): string
    {
        return $this->badgeColor;
    }

    public function isSearchable(): bool
    {
        return true;
    }

    public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
    {
        $safePage = min(1000, max(1, $page));
        $safeLimit = min(50, max(1, $limit));
        $trimmed = mb_strtolower(trim($query), 'UTF-8');

        $all = $this->loadRoutes();
        $filtered = $trimmed === ''
            ? $all
            : array_values(array_filter(
                $all,
                static fn (MenuSourceItem $item): bool => str_contains(mb_strtolower($item->label, 'UTF-8'), $trimmed)
                    || str_contains(mb_strtolower($item->entityId, 'UTF-8'), $trimmed)
                    || str_contains(mb_strtolower($item->url, 'UTF-8'), $trimmed),
            ));

        $total = count($filtered);
        $offset = ($safePage - 1) * $safeLimit;
        $slice = array_slice($filtered, $offset, $safeLimit);

        return new MenuSourceResult(
            items: $slice,
            page: $safePage,
            limit: $safeLimit,
            hasMore: ($offset + $safeLimit) < $total,
            total: $total,
        );
    }

    public function reset(): void
    {
        $this->cachedItems = null;
        $this->cachedItemsByKey = null;
        $this->resolvedItemCache = [];
        $this->cachedContextFingerprint = null;
    }

    public function resolveItem(string $entityId): ?MenuSourceItem
    {
        $this->syncRouterContext();

        if (array_key_exists($entityId, $this->resolvedItemCache)) {
            return $this->resolvedItemCache[$entityId];
        }

        if ($this->cachedItemsByKey !== null) {
            return $this->resolvedItemCache[$entityId] = $this->cachedItemsByKey[$entityId] ?? null;
        }

        if ($entityId === '' || !$this->matchesPatterns($entityId)) {
            return $this->resolvedItemCache[$entityId] = null;
        }

        // Fast-fail via the compiled URL generator before loading the full uncompiled RouteCollection.
        try {
            $url = $this->router->generate($entityId);
        } catch (\Throwable) {
            return $this->resolvedItemCache[$entityId] = null;
        }

        $route = $this->router->getRouteCollection()->get($entityId);
        if (!$route instanceof Route || !$this->isEligibleRoute($entityId, $route)) {
            return $this->resolvedItemCache[$entityId] = null;
        }

        return $this->resolvedItemCache[$entityId] = new MenuSourceItem(
            entityId: $entityId,
            label: $this->humanizeRouteName($entityId),
            url: $url,
            subtitle: $route->getPath(),
            route: $entityId,
            routeParams: [],
        );
    }

    /**
     * @return list<MenuSourceItem>
     */
    private function loadRoutes(): array
    {
        $this->syncRouterContext();

        if ($this->cachedItems !== null) {
            return $this->cachedItems;
        }

        $items = [];
        $byKey = [];
        foreach ($this->router->getRouteCollection()->all() as $rawName => $route) {
            $name = (string) $rawName;
            if (!$this->isEligibleRoute($name, $route)) {
                continue;
            }
            $item = $this->buildItem($name, $route);
            if ($item !== null) {
                $items[] = $item;
                $byKey[$name] = $item;
            }
        }

        usort($items, static fn (MenuSourceItem $a, MenuSourceItem $b): int => strcmp($a->label, $b->label));

        $this->cachedItemsByKey = $byKey;

        return $this->cachedItems = $items;
    }

    private function syncRouterContext(): void
    {
        $ctx = $this->router->getContext();
        $params = $ctx->getParameters();
        ksort($params);
        $paramParts = [];
        foreach ($params as $k => $v) {
            $keyStr = (string) $k;
            if ($v === null) {
                $type = 'null';
                $valStr = '';
            } elseif (is_bool($v)) {
                $type = 'bool';
                $valStr = $v ? '1' : '0';
            } elseif (is_int($v)) {
                $type = 'int';
                $valStr = (string) $v;
            } elseif (is_float($v)) {
                $type = 'float';
                $valStr = (string) $v;
            } elseif (is_string($v)) {
                $type = 'str';
                $valStr = $v;
            } elseif ($v instanceof \Stringable) {
                try {
                    $type = 'stringable';
                    $valStr = (string) $v;
                } catch (\Throwable) {
                    $type = 'obj';
                    $valStr = get_debug_type($v) . ':' . spl_object_id($v);
                }
            } elseif (is_object($v)) {
                $type = 'obj';
                $valStr = get_debug_type($v) . ':' . spl_object_id($v);
            } elseif (is_resource($v)) {
                $type = 'resource';
                $valStr = get_resource_type($v) . ':' . get_resource_id($v);
            } else {
                $type = get_debug_type($v);
                try {
                    $valStr = hash('sha256', serialize($v));
                } catch (\Throwable) {
                    $encoded = json_encode($this->normalizeUnserializableValue($v), \JSON_PARTIAL_OUTPUT_ON_ERROR);
                    $valStr = hash('sha256', is_string($encoded) ? $encoded : $type);
                }
            }
            $paramParts[] = sprintf('%s:%d:%s=%s:%d:%s', is_int($k) ? 'i' : 's', \strlen($keyStr), $keyStr, $type, \strlen($valStr), $valStr);
        }
        $fingerprint = strtolower($ctx->getScheme()) . "\0"
            . strtolower($ctx->getHost()) . "\0"
            . $ctx->getHttpPort() . "\0"
            . $ctx->getHttpsPort() . "\0"
            . $ctx->getBaseUrl() . "\0"
            . implode(';', $paramParts);

        if ($this->cachedContextFingerprint !== $fingerprint) {
            $this->cachedItems = null;
            $this->cachedItemsByKey = null;
            $this->resolvedItemCache = [];
            $this->cachedContextFingerprint = $fingerprint;
        }
    }

    private function normalizeUnserializableValue(mixed $val, int $depth = 0): mixed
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
                $out[$k] = $this->normalizeUnserializableValue($item, $depth + 1);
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

    private function isEligibleRoute(string $name, Route $route): bool
    {
        $methods = $route->getMethods();
        if ($methods !== [] && !in_array('GET', $methods, true)) {
            return false;
        }

        if (!$this->matchesPatterns($name)) {
            return false;
        }

        $defaults = $route->getDefaults();
        foreach ($route->compile()->getVariables() as $var) {
            if (!array_key_exists($var, $defaults)) {
                return false;
            }
        }

        return true;
    }

    private function buildItem(string $name, Route $route): ?MenuSourceItem
    {
        try {
            $url = $this->router->generate($name);
        } catch (\Throwable) {
            return null;
        }

        return new MenuSourceItem(
            entityId: $name,
            label: $this->humanizeRouteName($name),
            url: $url,
            subtitle: $route->getPath(),
            route: $name,
            routeParams: [],
        );
    }

    private function humanizeRouteName(string $name): string
    {
        $stripped = preg_replace('/^(app|site|front|web|public)[_.-]+/i', '', $name) ?? $name;
        $words = preg_replace('/[_.-]+/', ' ', $stripped) ?? $stripped;
        $trimmed = trim($words);

        return $trimmed !== '' ? mb_convert_case($trimmed, \MB_CASE_TITLE, 'UTF-8') : $name;
    }
}
