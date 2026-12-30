<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Source;

use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Url\RouteUrlResolver;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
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

    /** @var list<string>|null */
    private ?array $cachedSearchHaystacks = null;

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
        $utf8Query = preg_match('//u', $query) === 1 ? $query : mb_scrub($query, 'UTF-8');
        $cleanQuery = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8Query) ?? $utf8Query;
        $trimmed = mb_strtolower(mb_substr(trim($cleanQuery), 0, 120, 'UTF-8'), 'UTF-8');

        $all = $this->loadRoutes();
        if ($trimmed === '') {
            $filtered = $all;
        } else {
            $haystacks = $this->cachedSearchHaystacks ?? [];
            $filtered = [];
            foreach ($all as $idx => $item) {
                $haystack = $haystacks[$idx] ?? mb_strtolower($item->label . "\0" . $item->entityId . "\0" . $item->url, 'UTF-8');
                if (str_contains($haystack, $trimmed)) {
                    $filtered[] = $item;
                }
            }
        }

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
        $this->cachedSearchHaystacks = null;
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

        $route = $this->resolveRouteDefinition($this->router->getRouteCollection(), $entityId);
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

        $ctxLocaleRaw = $this->router->getContext()->getParameter('_locale');
        $ctxLocale = is_string($ctxLocaleRaw) ? trim($ctxLocaleRaw) : '';
        $shortCtxLocale = $ctxLocale !== '' && str_contains($ctxLocale, '_')
            ? (string) strstr($ctxLocale, '_', true)
            : $ctxLocale;

        $candidatesByName = [];
        foreach ($this->extractAllRoutes($this->router->getRouteCollection()) as $rawName => $route) {
            $rawNameStr = (string) $rawName;
            $canonicalRaw = $route->getDefault('_canonical_route');
            $effectiveName = is_string($canonicalRaw) && trim($canonicalRaw) !== '' ? trim($canonicalRaw) : $rawNameStr;
            if (!$this->isEligibleRoute($effectiveName, $route)) {
                continue;
            }
            $routeLocale = $route->getDefault('_locale');
            $priority = 1;
            if (is_string($routeLocale) && $ctxLocale !== '' && $routeLocale === $ctxLocale) {
                $priority = 5;
            } elseif (is_string($routeLocale) && $shortCtxLocale !== '' && $routeLocale === $shortCtxLocale) {
                $priority = 4;
            } elseif ($effectiveName === $rawNameStr) {
                $priority = 3;
            }
            if (!isset($candidatesByName[$effectiveName]) || $priority > $candidatesByName[$effectiveName]['priority']) {
                $candidatesByName[$effectiveName] = ['route' => $route, 'priority' => $priority];
            }
        }

        $items = [];
        $byKey = [];
        foreach ($candidatesByName as $rawEffectiveName => $entry) {
            $effectiveName = (string) $rawEffectiveName;
            $item = $this->buildItem($effectiveName, $entry['route']);
            if ($item !== null) {
                $items[] = $item;
                $byKey[$effectiveName] = $item;
            }
        }

        usort($items, static fn (MenuSourceItem $a, MenuSourceItem $b): int => strcmp($a->label, $b->label));

        $haystacks = [];
        foreach ($items as $item) {
            $haystacks[] = mb_strtolower($item->label . "\0" . $item->entityId . "\0" . $item->url, 'UTF-8');
        }
        $this->cachedSearchHaystacks = $haystacks;
        $this->cachedItemsByKey = $byKey;

        return $this->cachedItems = $items;
    }

    /**
     * @return array<string, Route>
     */
    private function extractAllRoutes(?RouteCollection $collection): array
    {
        return $collection !== null ? $collection->all() : [];
    }

    private function resolveRouteDefinition(?RouteCollection $collection, string $name): ?Route
    {
        if ($collection === null) {
            return null;
        }

        $ctxLocaleRaw = $this->router->getContext()->getParameter('_locale');
        $locale = is_string($ctxLocaleRaw) ? trim($ctxLocaleRaw) : '';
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

    private function syncRouterContext(): void
    {
        $fingerprint = RouteUrlResolver::buildContextState($this->router->getContext())['key'];

        if ($this->cachedContextFingerprint !== $fingerprint) {
            $this->cachedItems = null;
            $this->cachedItemsByKey = null;
            $this->resolvedItemCache = [];
            $this->cachedContextFingerprint = $fingerprint;
        }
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
