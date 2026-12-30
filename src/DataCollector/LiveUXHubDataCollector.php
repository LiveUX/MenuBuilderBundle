<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\DataCollector;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;

/**
 * Unified LiveUX Web Profiler Hub DataCollector.
 *
 * Aggregates all installed LiveUX bundle panels (FileManager, PageBuilder, MenuBuilder, Netgsm, ...)
 * under a single "LiveUX" Profiler sidebar menu and Web Debug Toolbar entry without requiring
 * a shared Composer package or overriding WebProfilerBundle templates.
 */
final class LiveUXHubDataCollector extends DataCollector
{
    /**
     * @var list<array{id: string, label: string, template: string, priority: int}>
     */
    private array $panels = [];

    /**
     * Per-render summary memoization across toolbar, sidebar, and panel blocks (never serialized).
     *
     * @var array<string, array{
     *     label: string,
     *     shortLabel: string,
     *     version: ?string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string, status?: string}>,
     * }>
     */
    private array $summaryMemo = [];

    /**
     * @param list<array{id: string, label: string, template: string, priority: int}> $panels
     */
    public function __construct(array $panels = [])
    {
        $this->panels = $panels;
        $this->data = [
            'panels' => $panels,
        ];
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $this->summaryMemo = [];
        $this->data = [
            'panels' => $this->panels,
        ];
    }

    public function getName(): string
    {
        return 'liveux';
    }

    public function reset(): void
    {
        $this->summaryMemo = [];
        $this->data = [
            'panels' => $this->panels,
        ];
    }

    /**
     * @return list<array{id: string, label: string, template: string, priority: int}>
     */
    public function getPanels(): array
    {
        /** @var list<array{id: string, label: string, template: string, priority: int}> $panels */
        $panels = is_array($this->data['panels'] ?? null) ? array_values($this->data['panels']) : [];

        return $panels;
    }

    /**
     * Extracts a normalized toolbar/tab summary from any LiveUX bundle DataCollector.
     *
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: ?string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string, status?: string}>,
     * }
     */
    public function summarize(object $collector, string $fallbackLabel): array
    {
        $memoKey = spl_object_id($collector) . "\0" . $fallbackLabel;
        if (isset($this->summaryMemo[$memoKey])) {
            return $this->summaryMemo[$memoKey];
        }

        if (method_exists($collector, 'getLiveuxProfilerSummary')) {
            try {
                $raw = $collector->getLiveuxProfilerSummary();
            } catch (\Throwable) {
                return $this->summaryMemo[$memoKey] = [
                    'label' => $fallbackLabel,
                    'shortLabel' => $fallbackLabel,
                    'version' => null,
                    'count' => 0,
                    'badge' => 'error',
                    'status' => 'warning',
                    'metrics' => [],
                ];
            }
            if (is_array($raw)) {
                return $this->summaryMemo[$memoKey] = $this->normalizeSummary($raw, $fallbackLabel);
            }
        }

        return $this->summaryMemo[$memoKey] = [
            'label' => $fallbackLabel,
            'shortLabel' => $fallbackLabel,
            'version' => null,
            'count' => 0,
            'badge' => null,
            'status' => 'normal',
            'metrics' => [],
        ];
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: ?string,
     *     count: int,
     *     badge: ?string,
     *     status: string,
     *     metrics: list<array{label: string, value: string, status?: string}>,
     * }
     */
    private function normalizeSummary(array $raw, string $fallbackLabel): array
    {
        $label = is_string($raw['label'] ?? null) && $raw['label'] !== '' ? $raw['label'] : $fallbackLabel;
        $shortLabel = is_string($raw['shortLabel'] ?? null) && $raw['shortLabel'] !== '' ? $raw['shortLabel'] : $label;
        $version = is_string($raw['version'] ?? null) && $raw['version'] !== '' ? $raw['version'] : null;
        $count = is_int($raw['count'] ?? null) ? $raw['count'] : 0;
        $badge = is_string($raw['badge'] ?? null) && $raw['badge'] !== '' ? $raw['badge'] : null;
        $rawStatus = is_string($raw['status'] ?? null) ? $raw['status'] : 'normal';
        $status = in_array($rawStatus, ['normal', 'success', 'warning', 'error'], true) ? $rawStatus : 'normal';

        return [
            'label' => $label,
            'shortLabel' => $shortLabel,
            'version' => $version,
            'count' => $count,
            'badge' => $badge,
            'status' => $status,
            'metrics' => $this->normalizeMetrics($raw['metrics'] ?? null),
        ];
    }

    /**
     * @return list<array{label: string, value: string, status?: string}>
     */
    private function normalizeMetrics(mixed $rawMetrics): array
    {
        if (!is_array($rawMetrics)) {
            return [];
        }

        $metrics = [];
        foreach ($rawMetrics as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entryLabel = is_string($entry['label'] ?? null) ? $entry['label'] : '';
            $rawValue = $entry['value'] ?? null;
            if (is_string($rawValue)) {
                $entryValue = $rawValue;
            } elseif (is_bool($rawValue)) {
                $entryValue = $rawValue ? 'true' : 'false';
            } elseif (is_int($rawValue) || (is_float($rawValue) && is_finite($rawValue))) {
                $entryValue = (string) $rawValue;
            } else {
                $entryValue = '';
            }
            if ($entryLabel === '') {
                continue;
            }
            $item = ['label' => $entryLabel, 'value' => $entryValue];
            $statusMap = [
                'green' => 'green',
                'success' => 'green',
                'yellow' => 'yellow',
                'warning' => 'yellow',
                'red' => 'red',
                'error' => 'red',
                'gray' => 'gray',
            ];
            if (is_string($entry['status'] ?? null) && isset($statusMap[$entry['status']])) {
                $item['status'] = $statusMap[$entry['status']];
            }
            $metrics[] = $item;
        }

        return $metrics;
    }
}
