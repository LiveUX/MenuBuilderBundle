<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

/**
 * Optional contract for menu sources whose resolved items, URLs, or dynamic children
 * depend on runtime context (such as tenant, store channel, locale variant, or permissions).
 */
interface CacheContextAwareMenuSourceInterface
{
    /**
     * Return false when resolved items/children must never be written to shared PSR-6 cache
     * (for example, strictly per-user results without a bounded context key).
     */
    public function isSharedCacheable(): bool;

    /**
     * Return a deterministic, bounded context fingerprint (max 256 ASCII/UTF-8 non-control bytes,
     * e.g. "tenant=acme|tier=b2b") included in MenuManager's resolved-tree cache key.
     */
    public function getCacheContextKey(): string;
}
