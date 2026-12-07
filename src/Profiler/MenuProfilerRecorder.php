<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Profiler;

use Symfony\Contracts\Service\ResetInterface;

final class MenuProfilerRecorder implements ResetInterface
{
    private const int MAX_ENTRIES = 200;

    /**
     * @var list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>
     */
    private array $entries = [];

    public function record(string $code, ?string $locale, int $itemCount, bool $cacheHit, float $durationMs): void
    {
        if (count($this->entries) >= self::MAX_ENTRIES) {
            return;
        }

        $this->entries[] = [
            'code' => $code,
            'locale' => $locale,
            'itemCount' => $itemCount,
            'cacheHit' => $cacheHit,
            'durationMs' => round($durationMs, 3),
        ];
    }

    /**
     * @return list<array{code: string, locale: ?string, itemCount: int, cacheHit: bool, durationMs: float}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    public function reset(): void
    {
        $this->entries = [];
    }
}
