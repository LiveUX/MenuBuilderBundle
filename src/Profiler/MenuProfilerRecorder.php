<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Profiler;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

final class MenuProfilerRecorder implements ResetInterface
{
    private const int MAX_ENTRIES = 200;

    /**
     * Fallback bucket used in CLI or when RequestStack is unavailable.
     *
     * @var list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>
     */
    private array $entries = [];

    /**
     * Per-request entries so ESI / sub-requests never inherit parent request menu renders.
     *
     * @var \WeakMap<Request, list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>>
     */
    private \WeakMap $entriesByRequest;

    public function __construct(
        private readonly ?RequestStack $requestStack = null,
    ) {
        $this->entriesByRequest = new \WeakMap();
    }

    public function record(string $code, ?string $locale, int $itemCount, bool $cacheHit, float $durationMs): void
    {
        $entry = [
            'code' => $code,
            'locale' => $locale,
            'itemCount' => $itemCount,
            'cacheHit' => $cacheHit,
            'durationMs' => round($durationMs, 3),
        ];

        $request = $this->requestStack?->getCurrentRequest();
        if ($request instanceof Request) {
            $list = $this->entriesByRequest[$request] ?? [];
            if (count($list) >= self::MAX_ENTRIES) {
                return;
            }
            $list[] = $entry;
            $this->entriesByRequest[$request] = $list;

            return;
        }

        if (count($this->entries) >= self::MAX_ENTRIES) {
            return;
        }

        $this->entries[] = $entry;
    }

    /**
     * @return list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>
     */
    public function getEntries(?Request $request = null): array
    {
        if ($request instanceof Request) {
            if (isset($this->entriesByRequest[$request])) {
                return $this->entriesByRequest[$request];
            }

            // When instantiated without RequestStack (e.g., direct unit tests), fall back to unscoped entries.
            return $this->requestStack === null ? $this->entries : [];
        }

        $current = $this->requestStack?->getCurrentRequest();
        if ($current instanceof Request) {
            return $this->entriesByRequest[$current] ?? [];
        }

        return $this->entries;
    }

    public function reset(): void
    {
        $this->entries = [];
        $this->entriesByRequest = new \WeakMap();
    }
}
