<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DataCollector;

use LiveUX\MenuBuilderBundle\MenuBuilderBundle;
use LiveUX\MenuBuilderBundle\Profiler\MenuProfilerRecorder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;

final class MenuDataCollector extends DataCollector
{
    public function __construct(
        private readonly MenuProfilerRecorder $recorder,
    ) {
        $this->data = [
            'menus' => [],
            'total_items' => 0,
            'total_duration_ms' => 0.0,
            'cache_hits' => 0,
        ];
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $entries = $this->recorder->getEntries($request);
        $totalItems = 0;
        $totalDuration = 0.0;
        $cacheHits = 0;

        foreach ($entries as $entry) {
            $totalItems += $entry['itemCount'];
            $totalDuration += $entry['durationMs'];
            if ($entry['cacheHit']) {
                ++$cacheHits;
            }
        }

        $this->data = [
            'menus' => $entries,
            'total_items' => $totalItems,
            'total_duration_ms' => round($totalDuration, 3),
            'cache_hits' => $cacheHits,
        ];
    }

    public function getName(): string
    {
        return 'liveux_menu_builder';
    }

    public function reset(): void
    {
        $this->recorder->reset();
        $this->data = [
            'menus' => [],
            'total_items' => 0,
            'total_duration_ms' => 0.0,
            'cache_hits' => 0,
        ];
    }

    /**
     * @return list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>
     */
    public function getMenus(): array
    {
        /** @var list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}> $menus */
        $menus = is_array($this->data['menus'] ?? null) ? $this->data['menus'] : [];

        return $menus;
    }

    public function getMenuCount(): int
    {
        return count($this->getMenus());
    }

    public function getTotalItems(): int
    {
        return is_int($this->data['total_items'] ?? null) ? $this->data['total_items'] : 0;
    }

    public function getTotalDurationMs(): float
    {
        return is_float($this->data['total_duration_ms'] ?? null) || is_int($this->data['total_duration_ms'] ?? null)
            ? (float) $this->data['total_duration_ms']
            : 0.0;
    }

    public function getCacheHits(): int
    {
        return is_int($this->data['cache_hits'] ?? null) ? $this->data['cache_hits'] : 0;
    }

    /**
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string}>,
     * }
     */
    public function getLiveuxProfilerSummary(): array
    {
        $menuCount = $this->getMenuCount();
        $totalItems = $this->getTotalItems();
        $cacheHits = $this->getCacheHits();
        $totalDurationMs = $this->getTotalDurationMs();

        return [
            'label' => 'MenuBuilder',
            'shortLabel' => 'Menus',
            'version' => MenuBuilderBundle::VERSION,
            'count' => $menuCount,
            'badge' => $menuCount > 0 ? (string) $menuCount : null,
            'status' => 'normal',
            'metrics' => [
                ['label' => 'Rendered Menus', 'value' => (string) $menuCount],
                ['label' => 'Total Items', 'value' => (string) $totalItems],
                ['label' => 'Cache Hits', 'value' => sprintf('%d / %d', $cacheHits, $menuCount)],
                ['label' => 'Total Time', 'value' => number_format($totalDurationMs, 2) . ' ms'],
            ],
        ];
    }
}
