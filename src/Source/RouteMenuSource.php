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

    /**
     * @param list<string> $includePatterns Regex patterns; when non-empty, only matching routes are included
     * @param list<string> $excludePatterns Regex patterns excluded from the route list
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly string $label = 'Application Routes',
        private readonly string $badgeColor = '#0ea5e9',
        private readonly array $includePatterns = [],
        private readonly array $excludePatterns = ['/^_/', '/^panel_/', '/^admin_/', '/^api_/', '/^liveux_/', '/^ux_/'],
    ) {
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
    }

    public function resolveItem(string $entityId): ?MenuSourceItem
    {
        $route = $this->router->getRouteCollection()->get($entityId);
        if (!$route instanceof Route || !$this->isEligibleRoute($entityId, $route)) {
            return null;
        }

        return $this->buildItem($entityId, $route);
    }

    /**
     * @return list<MenuSourceItem>
     */
    private function loadRoutes(): array
    {
        if ($this->cachedItems !== null) {
            return $this->cachedItems;
        }

        $items = [];
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            if (!$this->isEligibleRoute($name, $route)) {
                continue;
            }
            $item = $this->buildItem($name, $route);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        usort($items, static fn (MenuSourceItem $a, MenuSourceItem $b): int => strcmp($a->label, $b->label));

        return $this->cachedItems = $items;
    }

    private function isEligibleRoute(string $name, Route $route): bool
    {
        $methods = $route->getMethods();
        if ($methods !== [] && !in_array('GET', $methods, true)) {
            return false;
        }

        foreach ($this->excludePatterns as $pattern) {
            if (@preg_match($pattern, $name) === 1) {
                return false;
            }
        }

        if ($this->includePatterns !== []) {
            $matched = false;
            foreach ($this->includePatterns as $pattern) {
                if (@preg_match($pattern, $name) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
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
