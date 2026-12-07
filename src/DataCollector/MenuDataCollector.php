<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DataCollector;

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
        $entries = $this->recorder->getEntries();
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
}
