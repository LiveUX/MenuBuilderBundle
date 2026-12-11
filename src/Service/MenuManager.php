<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Service;

use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Event\MenuBeforeSaveEvent;
use LiveUX\MenuBuilderBundle\Event\MenuSavedEvent;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Exception\MenuAlreadyExistsException;
use LiveUX\MenuBuilderBundle\Exception\MenuVersionConflictException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Profiler\MenuProfilerRecorder;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Storage\DoctrineDbalMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Storage\JsonFileMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\MenuBuilderBundle\Url\SourceEntityUrlResolver;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

final class MenuManager implements ResetInterface
{
    private const int MAX_REVISIONS = 10;
    private const int MAX_DYNAMIC_NODES = 500;

    /** @var array<string, list<MenuItemNode>> */
    private array $resolvedTreeMemoryCache = [];

    /** @var array<string, bool> */
    private array $existenceMemoryCache = [];

    private int $runtimeVersion = 0;

    public function __construct(
        private readonly MenuStorageInterface $storage,
        private readonly TreeValidator $validator,
        private readonly TreeSerializer $serializer,
        private readonly ChainUrlResolver $urlResolver,
        private readonly MenuSecurityChecker $securityChecker,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?CacheInterface $cache = null,
        private readonly int $cacheTtl = 3600,
        private readonly ?MenuProfilerRecorder $profilerRecorder = null,
        private readonly ?MenuSourceRegistry $sourceRegistry = null,
    ) {
    }

    public function reset(): void
    {
        $this->resolvedTreeMemoryCache = [];
        $this->existenceMemoryCache = [];
        ++$this->runtimeVersion;
    }

    public function getRuntimeVersion(): int
    {
        return $this->runtimeVersion;
    }

    public function getSecurityCacheContextKey(): string
    {
        return $this->securityChecker->getCacheContextKey();
    }

    public function getMenu(string $code, ?string $locale = null): ?MenuDefinition
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        return $this->storage->find($code, $locale);
    }

    /**
     * Cache-aware existence check (including locale fallback to global menu) used by KnpMenuProvider.
     */
    public function hasMenu(string $code, ?string $locale = null): bool
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $memKey = $code . "\0" . ($locale ?? '*');
        if (array_key_exists($memKey, $this->existenceMemoryCache)) {
            return $this->existenceMemoryCache[$memKey];
        }

        $loader = fn (): bool => $this->findPublishedMenu($code, $locale) !== null;

        if ($this->cache === null || $this->cacheTtl <= 0) {
            return $this->existenceMemoryCache[$memKey] = $loader();
        }

        $version = $this->getMenuCacheVersion($code);
        $cacheKey = 'liveux_mb_exists_' . substr(hash('sha256', $code . "\0" . ($locale ?? '*') . "\0" . $version), 0, 28);

        /** @var bool $exists */
        $exists = $this->cache->get($cacheKey, function (ItemInterface $item) use ($loader, $code): bool {
            $item->expiresAfter($this->cacheTtl);
            if ($this->cache instanceof TagAwareCacheInterface) {
                $item->tag(['liveux_menu', $this->menuCacheTag($code)]);
            }

            return $loader();
        });

        return $this->existenceMemoryCache[$memKey] = $exists;
    }

    public function getOrCreateMenu(string $code, ?string $name = null, int $maxDepth = 4, ?string $locale = null): MenuDefinition
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $existing = $this->storage->find($code, $locale);
        if ($existing !== null) {
            return $existing;
        }

        return new MenuDefinition(
            code: $code,
            name: $name ?? ucfirst(str_replace(['-', '_'], ' ', $code)),
            items: [],
            maxDepth: $maxDepth,
            locale: $locale,
        );
    }

    /**
     * @param array<int, mixed> $rawItems
     */
    public function saveRawTree(
        string $code,
        array $rawItems,
        ?string $name = null,
        ?int $maxDepth = null,
        ?string $locale = null,
        ?string $expectedVersion = null,
        bool $forceOverwrite = false,
        bool $asDraft = false,
        ?string $savedBy = null,
        bool $preserveDraft = false,
        int $defaultMaxDepth = 4,
        ?int $maxDepthCeiling = null,
    ): MenuDefinition {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $existing = $this->storage->find($code, $locale);
        if (
            $expectedVersion !== null
            && $expectedVersion !== ''
            && !$forceOverwrite
            && $existing !== null
            && $existing->getVersionHash() !== $expectedVersion
        ) {
            throw new MenuVersionConflictException($existing->getVersionHash());
        }

        $cleanName = $name !== null && trim($name) !== '' ? $this->sanitizeMenuName($name, $code) : null;
        $effectiveMaxDepth = $maxDepth ?? ($existing !== null ? $existing->maxDepth : $defaultMaxDepth);
        if ($maxDepthCeiling !== null) {
            $effectiveMaxDepth = min($maxDepthCeiling, max(1, $effectiveMaxDepth));
        }

        $base = $existing ?? new MenuDefinition(
            code: $code,
            name: $cleanName ?? ucfirst(str_replace(['-', '_'], ' ', $code)),
            items: [],
            maxDepth: $effectiveMaxDepth,
            locale: $locale,
        );

        $actor = $savedBy !== null && trim($savedBy) !== ''
            ? trim($savedBy)
            : $this->securityChecker->getCurrentUserIdentifier();

        $nodes = $this->serializer->denormalizeItems($rawItems);
        if ($asDraft) {
            return $this->saveDraftTree($base, $nodes, $effectiveMaxDepth, $actor, $existing === null);
        }

        $candidate = new MenuDefinition(
            code: $base->code,
            name: $cleanName ?? $base->name,
            items: $nodes,
            maxDepth: $effectiveMaxDepth,
            locale: $locale ?? $base->locale,
            metadata: $base->metadata,
            updatedAt: new \DateTimeImmutable(),
        );

        $metadata = $this->appendRevisionSnapshot($base, $candidate, $actor);
        unset($metadata['neverPublished']);
        if (!$preserveDraft) {
            unset($metadata['draft']);
        }
        if ($actor !== null) {
            $metadata['lastSavedBy'] = $actor;
        }

        return $this->save($candidate->withMetadata($metadata));
    }

    public function discardDraft(
        string $code,
        ?string $locale = null,
        ?string $expectedVersion = null,
        bool $forceOverwrite = false,
    ): ?MenuDefinition {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $menu = $this->storage->find($code, $locale);
        if ($menu === null) {
            return null;
        }

        if (
            $expectedVersion !== null
            && $expectedVersion !== ''
            && !$forceOverwrite
            && $menu->getVersionHash() !== $expectedVersion
        ) {
            throw new MenuVersionConflictException($menu->getVersionHash());
        }

        if (!array_key_exists('draft', $menu->metadata)) {
            return $menu;
        }

        if (($menu->metadata['neverPublished'] ?? false) === true) {
            $this->storage->delete($code, $locale);
            $this->invalidateCache($code, $locale);

            return null;
        }

        $metadata = $menu->metadata;
        unset($metadata['draft']);
        $updated = new MenuDefinition(
            code: $menu->code,
            name: $menu->name,
            items: $menu->items,
            maxDepth: $menu->maxDepth,
            locale: $menu->locale,
            metadata: $metadata,
            updatedAt: new \DateTimeImmutable(),
        );
        $this->storage->save($updated);
        $this->clearExistenceMemoryCache($code);
        ++$this->runtimeVersion;

        return $updated;
    }

    /**
     * Returns draft items if a draft exists on the menu, otherwise null.
     *
     * @return list<MenuItemNode>|null
     */
    public function getDraftItems(MenuDefinition $menu): ?array
    {
        $draft = $menu->metadata['draft'] ?? null;
        if (!is_array($draft) || !isset($draft['items']) || !is_array($draft['items'])) {
            return null;
        }

        try {
            return $this->serializer->denormalizeItems(array_values($draft['items']));
        } catch (InvalidMenuTreeException) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRevisions(string $code, ?string $locale = null): array
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $menu = $this->storage->find($code, $locale);
        if ($menu === null) {
            return [];
        }

        $rawRevisions = $menu->metadata['revisions'] ?? null;
        if (!is_array($rawRevisions)) {
            return [];
        }

        $revisions = [];
        foreach ($rawRevisions as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $normalized = [];
            foreach ($entry as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }
            if ($normalized !== []) {
                $revisions[] = $normalized;
            }
        }

        return $revisions;
    }

    /**
     * Single-pass inspection returning both broken entity node IDs and stale labels using ONE batch warmup.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return array{brokenIds: list<string>, staleLabels: array<string, array{current: string, fresh: string}>}
     */
    public function inspectNodes(array $nodes): array
    {
        if ($nodes === []) {
            return ['brokenIds' => [], 'staleLabels' => []];
        }

        $this->urlResolver->warmUpForTree($nodes);
        try {
            $broken = [];
            $stale = [];
            $this->collectNodeHealth($nodes, $broken, $stale);

            return [
                'brokenIds' => $broken,
                'staleLabels' => $stale,
            ];
        } finally {
            $this->urlResolver->reset();
        }
    }

    /**
     * Returns IDs of entity-backed nodes whose underlying entity no longer exists or is unpublished.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return list<string>
     */
    public function findBrokenNodeIds(array $nodes): array
    {
        return $this->inspectNodes($nodes)['brokenIds'];
    }

    /**
     * Finds entity-backed nodes whose saved label differs from the current live entity label.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return array<string, array{current: string, fresh: string}>
     */
    public function findStaleLabels(array $nodes): array
    {
        return $this->inspectNodes($nodes)['staleLabels'];
    }

    /**
     * Clones a stored menu into a new code/locale with fresh unique item IDs.
     */
    public function cloneMenu(
        string $fromCode,
        ?string $fromLocale,
        string $toCode,
        ?string $toLocale = null,
        ?string $name = null,
    ): MenuDefinition {
        $this->validator->assertValidCode($fromCode);
        $fromLocale = $this->normalizeLocale($fromLocale);
        $this->validator->assertValidCode($toCode);
        $toLocale = $this->normalizeLocale($toLocale);

        $source = $this->storage->find($fromCode, $fromLocale);
        if ($source === null && $fromLocale !== null) {
            $source = $this->storage->find($fromCode, null);
        }
        if ($source === null) {
            throw new \InvalidArgumentException(sprintf('Source menu "%s" not found.', $fromCode));
        }

        $sourceItems = $source->items !== [] ? $source->items : ($this->getDraftItems($source) ?? []);
        $cloned = $this->cloneNodesWithFreshIds($sourceItems);

        return $this->saveRawTree(
            code: $toCode,
            rawItems: $this->serializer->normalizeItems($cloned),
            name: $name ?? $source->name,
            maxDepth: $source->maxDepth,
            locale: $toLocale,
            forceOverwrite: true,
        );
    }

    /**
     * Returns cloned MenuItemNode trees with fresh unique IDs from an existing menu.
     * Falls back to draft items when the source locale has no published items yet.
     *
     * @return list<MenuItemNode>
     */
    public function getClonedNodes(string $fromCode, ?string $fromLocale = null): array
    {
        $this->validator->assertValidCode($fromCode);
        $fromLocale = $this->normalizeLocale($fromLocale);

        $source = $this->storage->find($fromCode, $fromLocale);
        if ($source === null && $fromLocale !== null) {
            $source = $this->storage->find($fromCode, null);
        }
        if ($source === null) {
            throw new \InvalidArgumentException(sprintf('Source menu "%s" not found.', $fromCode));
        }

        $sourceItems = $source->items !== [] ? $source->items : ($this->getDraftItems($source) ?? []);

        return $this->cloneNodesWithFreshIds($sourceItems);
    }

    /**
     * Returns normalized cloned items with fresh unique IDs from an existing menu.
     * Falls back to draft items when the source locale has no published items yet.
     *
     * @return list<array<string, mixed>>
     */
    public function getClonedRawItems(string $fromCode, ?string $fromLocale = null): array
    {
        return $this->serializer->normalizeItems($this->getClonedNodes($fromCode, $fromLocale));
    }

    /**
     * Creates a new menu definition, optionally pre-populating items from an existing menu.
     * Fails with MenuAlreadyExistsException if any row for the target code already exists.
     */
    public function createMenu(
        string $code,
        string $name,
        int $maxDepth = 4,
        ?string $locale = null,
        ?string $fromCode = null,
        ?string $fromLocale = null,
    ): MenuDefinition {
        $this->validator->assertValidCode($code);
        if (\strlen($code) > 64) {
            throw new InvalidMenuTreeException('Menu code cannot exceed 64 characters.');
        }
        $locale = $this->normalizeLocale($locale);

        if ($this->hasAnyStoredMenuWithCode($code)) {
            throw new MenuAlreadyExistsException($code);
        }

        $cleanName = $this->sanitizeMenuName($name, $code);
        $nodes = ($fromCode !== null && trim($fromCode) !== '')
            ? $this->getClonedNodes(trim($fromCode), $fromLocale)
            : [];
        $actor = $this->securityChecker->getCurrentUserIdentifier();
        $metadata = $actor !== null ? ['lastSavedBy' => $actor] : [];
        $candidate = new MenuDefinition(
            code: $code,
            name: $cleanName,
            items: $nodes,
            maxDepth: $maxDepth,
            locale: $locale,
            metadata: $metadata,
            updatedAt: new \DateTimeImmutable(),
        );

        if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
            $this->assertValidMenu($candidate);
            $beforeEvent = new MenuBeforeSaveEvent($candidate);
            $this->eventDispatcher?->dispatch($beforeEvent);
            $finalMenu = $beforeEvent->getMenu();
            if ($finalMenu !== $candidate) {
                $finalMenu = $this->normalizeMenuLocale($finalMenu);
                $this->assertValidMenu($finalMenu);
                if (\strlen($finalMenu->code) > 64) {
                    throw new InvalidMenuTreeException('Menu code cannot exceed 64 characters.');
                }
            }

            if (!$this->storage->insertIfAbsent($finalMenu)) {
                throw new MenuAlreadyExistsException($finalMenu->code);
            }

            $this->invalidateCache($finalMenu->code, $finalMenu->locale);
            $this->eventDispatcher?->dispatch(new MenuSavedEvent($finalMenu));

            return $finalMenu;
        }

        return $this->save($candidate);
    }

    /**
     * Updates menu display name and maxDepth without discarding items, drafts, or revisions.
     */
    public function updateMenuSettings(
        string $code,
        string $name,
        ?int $maxDepth = null,
        ?string $locale = null,
        ?string $expectedVersion = null,
        bool $forceOverwrite = false,
        int $defaultMaxDepth = 4,
        ?int $maxDepthCeiling = null,
    ): MenuDefinition {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $cleanName = $this->sanitizeMenuName($name, null);
        if ($cleanName === '') {
            throw new InvalidMenuTreeException('Menu name cannot be empty.');
        }

        $existing = $this->storage->find($code, $locale);
        if (
            $expectedVersion !== null
            && $expectedVersion !== ''
            && !$forceOverwrite
            && $existing !== null
            && $existing->getVersionHash() !== $expectedVersion
        ) {
            throw new MenuVersionConflictException($existing->getVersionHash());
        }

        $effectiveMaxDepth = $maxDepth ?? ($existing !== null ? $existing->maxDepth : $defaultMaxDepth);
        if ($maxDepthCeiling !== null) {
            $effectiveMaxDepth = min($maxDepthCeiling, max(1, $effectiveMaxDepth));
        }

        $liveItems = $existing !== null ? $existing->items : [];
        $this->validator->validate($liveItems, $effectiveMaxDepth);

        if ($existing !== null) {
            $draftItems = $this->getDraftItems($existing);
            if ($draftItems !== null) {
                $this->validator->validate($draftItems, $effectiveMaxDepth);
            }
        }

        $metadata = $existing !== null ? $existing->metadata : [];
        if ($existing === null && $locale !== null && $this->storage->find($code, null) !== null) {
            // Keep global fallback active until items are actually published for this locale.
            $metadata['neverPublished'] = true;
        }
        $actor = $this->securityChecker->getCurrentUserIdentifier();
        if ($actor !== null) {
            $metadata['lastSavedBy'] = $actor;
        }

        $updated = new MenuDefinition(
            code: $code,
            name: $cleanName,
            items: $liveItems,
            maxDepth: $effectiveMaxDepth,
            locale: $locale,
            metadata: $metadata,
            updatedAt: new \DateTimeImmutable(),
        );

        return $this->save($updated);
    }

    /**
     * Lists all persisted menus with summary metadata.
     *
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function listMenus(): array
    {
        if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
            $list = $this->storage->listSummaries();
        } else {
            $list = [];
            foreach ($this->storage->findAll() as $menu) {
                $draftMeta = isset($menu->metadata['draft']) && is_array($menu->metadata['draft'])
                    ? $menu->metadata['draft']
                    : null;
                if ($draftMeta !== null && isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
                    $itemCount = $draftMeta['itemCount'];
                } else {
                    $editorItems = $draftMeta !== null ? ($this->getDraftItems($menu) ?? $menu->items) : $menu->items;
                    $itemCount = $this->countTreeNodes($editorItems);
                }
                $list[] = [
                    'code' => $menu->code,
                    'name' => $menu->name,
                    'locale' => $menu->locale,
                    'maxDepth' => $menu->maxDepth,
                    'itemCount' => $itemCount,
                    'hasDraft' => $draftMeta !== null,
                ];
            }
        }

        usort($list, static function (array $a, array $b): int {
            $cmp = strcmp($a['code'], $b['code']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($a['locale'] ?? ''), (string) ($b['locale'] ?? ''));
        });

        return $list;
    }

    /**
     * Returns item counts and draft presence per requested locale for a given menu code.
     *
     * @param list<string> $locales
     *
     * @return list<array{locale: string, itemCount: int, hasDraft: bool}>
     */
    public function getLocaleSummaries(string $code, array $locales): array
    {
        $this->validator->assertValidCode($code);

        $seen = [];
        $validLocales = [];
        foreach ($locales as $loc) {
            $trimmed = trim($loc);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }
            $this->validator->assertValidLocale($trimmed);
            $seen[$trimmed] = true;
            $validLocales[] = $trimmed;
        }

        if ($validLocales === []) {
            return [];
        }

        $preloaded = $this->storage instanceof DoctrineDbalMenuStorage
            ? $this->storage->findByCodeAndLocales($code, $validLocales)
            : null;

        $summaries = [];
        foreach ($validLocales as $trimmed) {
            $menu = $preloaded !== null
                ? ($preloaded[$trimmed] ?? null)
                : $this->storage->find($code, $trimmed);
            $draftMeta = $menu !== null && isset($menu->metadata['draft']) && is_array($menu->metadata['draft'])
                ? $menu->metadata['draft']
                : null;
            if ($menu === null) {
                $itemCount = 0;
            } elseif ($draftMeta !== null && isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
                $itemCount = $draftMeta['itemCount'];
            } else {
                $editorItems = $draftMeta !== null ? ($this->getDraftItems($menu) ?? $menu->items) : $menu->items;
                $itemCount = $this->countTreeNodes($editorItems);
            }
            $summaries[] = [
                'locale' => $trimmed,
                'itemCount' => $itemCount,
                'hasDraft' => $draftMeta !== null,
            ];
        }

        return $summaries;
    }

    /**
     * Scans all stored menus and returns detailed reports for menus containing broken entity links.
     *
     * @return list<array{code: string, locale: ?string, brokenItems: list<array{id: string, type: string, entityId: string, label: string}>}>
     */
    public function checkAllMenusForBrokenLinks(): array
    {
        $reports = [];
        foreach ($this->storage->findAll() as $menu) {
            if ($menu->items === []) {
                continue;
            }

            $this->urlResolver->warmUpForTree($menu->items);
            try {
                $brokenItems = [];
                $this->collectBrokenItems($menu->items, $brokenItems);
            } finally {
                $this->urlResolver->reset();
            }

            if ($brokenItems !== []) {
                $reports[] = [
                    'code' => $menu->code,
                    'locale' => $menu->locale,
                    'brokenItems' => $brokenItems,
                ];
            }
        }

        return $reports;
    }

    /**
     * Removes broken entity nodes from a menu and persists the cleaned tree while preserving any server draft.
     *
     * @param list<string>|null $precomputedBrokenIds Optional already-computed broken IDs to avoid double-scanning
     *
     * @return int Number of broken nodes removed
     */
    public function pruneBrokenNodes(string $code, ?string $locale = null, ?array $precomputedBrokenIds = null): int
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $menu = $this->storage->find($code, $locale);
        if ($menu === null || $menu->items === []) {
            return 0;
        }

        $brokenIds = $precomputedBrokenIds ?? $this->findBrokenNodeIds($menu->items);
        if ($brokenIds === []) {
            return 0;
        }

        $brokenLookup = array_fill_keys($brokenIds, true);
        $removed = 0;
        $cleaned = $this->removeNodesByIds($menu->items, $brokenLookup, $removed);
        if ($removed > 0) {
            $this->saveRawTree(
                code: $menu->code,
                rawItems: $this->serializer->normalizeItems($cleaned),
                name: $menu->name,
                maxDepth: $menu->maxDepth,
                locale: $menu->locale,
                forceOverwrite: true,
                preserveDraft: true,
            );
        }

        return $removed;
    }

    public function save(MenuDefinition $menu): MenuDefinition
    {
        $menu = $this->normalizeMenuLocale($menu);
        $this->assertValidMenu($menu);

        if ($this->eventDispatcher !== null) {
            $beforeEvent = new MenuBeforeSaveEvent($menu);
            $this->eventDispatcher->dispatch($beforeEvent);
            $mutated = $beforeEvent->getMenu();
            if ($mutated !== $menu) {
                $mutated = $this->normalizeMenuLocale($mutated);
                $this->assertValidMenu($mutated);
                $menu = $mutated;
            }
        }

        $this->storage->save($menu);
        $this->invalidateCache($menu->code, $menu->locale);

        if ($this->eventDispatcher !== null) {
            $this->eventDispatcher->dispatch(new MenuSavedEvent($menu));
        }

        return $menu;
    }

    public function deleteMenu(string $code, ?string $locale = null): void
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $this->storage->delete($code, $locale);
        $this->invalidateCache($code, $locale);
    }

    /**
     * Deletes a menu across all stored locales (or the global entry if none exist).
     */
    public function deleteMenuAllLocales(string $code): int
    {
        $this->validator->assertValidCode($code);

        if (
            $this->storage instanceof DoctrineDbalMenuStorage
            || $this->storage instanceof JsonFileMenuStorage
            || $this->storage instanceof InMemoryMenuStorage
        ) {
            $deleted = $this->storage->deleteByCode($code);
        } else {
            $deleted = 0;
            foreach ($this->storage->findAll() as $stored) {
                if ($stored->code === $code) {
                    $this->storage->delete($code, $stored->locale);
                    ++$deleted;
                }
            }

            if ($deleted === 0) {
                $this->storage->delete($code, null);
            }
        }

        $this->invalidateCache($code, null);

        return $deleted;
    }

    /**
     * Returns resolved, visible, role-filtered menu items ready for frontend rendering.
     *
     * @return list<MenuItemNode>
     */
    public function getRenderableItems(string $code, ?string $locale = null): array
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $startedAt = hrtime(true);
        $cacheHit = true;
        $resolvedTree = $this->getResolvedTree($code, $locale, $cacheHit);
        $filtered = $this->filterForCurrentUser($resolvedTree, new \DateTimeImmutable());

        if ($this->profilerRecorder !== null) {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            $this->profilerRecorder->record($code, $locale, $this->countTreeNodes($filtered), $cacheHit, $durationMs);
        }

        return $filtered;
    }

    /**
     * Bumps the menu code version token and invalidates matching cache tags (when supported)
     * so all localized & global cache entries for this menu code are invalidated in O(1).
     */
    public function invalidateCache(string $code, ?string $locale = null): void
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $prefix = $code . "\0";
        foreach (array_keys($this->resolvedTreeMemoryCache) as $memKey) {
            if (str_starts_with($memKey, $prefix)) {
                unset($this->resolvedTreeMemoryCache[$memKey]);
            }
        }
        $this->clearExistenceMemoryCache($code);
        ++$this->runtimeVersion;

        if ($this->cache === null) {
            return;
        }

        $this->cache->delete($this->versionCacheKey($code));
        if ($this->cache instanceof TagAwareCacheInterface) {
            $this->cache->invalidateTags([$this->menuCacheTag($code)]);
        }
    }

    /**
     * Invalidates cache entries for every stored menu (used by Doctrine entity listeners).
     * Uses O(1) tag invalidation (0 SQL queries) when TagAwareCacheInterface is configured,
     * and lightweight SELECT DISTINCT code on Doctrine DBAL otherwise.
     */
    public function invalidateAllCaches(): void
    {
        $this->reset();

        if ($this->cache === null) {
            return;
        }

        if ($this->cache instanceof TagAwareCacheInterface) {
            $this->cache->invalidateTags(['liveux_menu']);

            return;
        }

        if ($this->storage instanceof DoctrineDbalMenuStorage) {
            foreach ($this->storage->findAllCodes() as $code) {
                $this->cache->delete($this->versionCacheKey($code));
            }

            return;
        }

        $seen = [];
        foreach ($this->storage->findAll() as $menu) {
            if (isset($seen[$menu->code])) {
                continue;
            }
            $seen[$menu->code] = true;
            $this->cache->delete($this->versionCacheKey($menu->code));
        }
    }

    public function isCacheEnabled(): bool
    {
        return $this->cache !== null && $this->cacheTtl > 0;
    }

    /**
     * Returns a compact, cache-aware ETag token for HTTP caching / ESI fragment keys.
     */
    public function getMenuEtag(string $code, ?string $locale = null): string
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        if ($this->cache !== null && $this->cacheTtl > 0) {
            $token = $this->getMenuCacheVersion($code);
        } else {
            $menu = $this->findPublishedMenu($code, $locale);
            $token = $menu !== null ? $menu->getItemsHash() : 'empty';
        }

        return 'lmb-' . substr(hash('sha256', $code . "\0" . ($locale ?? '*') . "\0" . $token), 0, 16);
    }

    private function normalizeLocale(?string $locale): ?string
    {
        $this->validator->assertValidLocale($locale);

        return $locale !== null && trim($locale) !== '' ? trim($locale) : null;
    }

    private function normalizeMenuLocale(MenuDefinition $menu): MenuDefinition
    {
        if ($menu->locale === null) {
            return $menu;
        }

        $trimmed = trim($menu->locale);
        if ($trimmed === $menu->locale && $trimmed !== '') {
            return $menu;
        }

        return new MenuDefinition(
            code: $menu->code,
            name: $menu->name,
            items: $menu->items,
            maxDepth: $menu->maxDepth,
            locale: $trimmed !== '' ? $trimmed : null,
            metadata: $menu->metadata,
            updatedAt: $menu->updatedAt,
        );
    }

    private function assertValidMenu(MenuDefinition $menu): void
    {
        $this->validator->assertValidCode($menu->code);
        $this->validator->assertValidLocale($menu->locale);
        $this->validator->validate($menu->items, $menu->maxDepth);
        $this->validateExpressionsRecursively($menu->items);
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function validateExpressionsRecursively(array $nodes): void
    {
        if (!$this->securityChecker->isExpressionLanguageAvailable()) {
            return;
        }

        foreach ($nodes as $node) {
            if ($node->visibilityExpression !== null && $node->visibilityExpression !== '') {
                $this->securityChecker->validateVisibilityExpression($node->visibilityExpression);
            }
            if ($node->children !== []) {
                $this->validateExpressionsRecursively($node->children);
            }
        }
    }

    private function clearExistenceMemoryCache(string $code): void
    {
        $prefix = $code . "\0";
        foreach (array_keys($this->existenceMemoryCache) as $memKey) {
            if (str_starts_with($memKey, $prefix)) {
                unset($this->existenceMemoryCache[$memKey]);
            }
        }
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function saveDraftTree(MenuDefinition $base, array $nodes, int $maxDepth, ?string $savedBy = null, bool $isNewRecord = false): MenuDefinition
    {
        $effectiveMaxDepth = $isNewRecord ? $maxDepth : min($base->maxDepth, $maxDepth);
        $this->validator->validate($nodes, $effectiveMaxDepth);
        $this->validateExpressionsRecursively($nodes);

        $now = new \DateTimeImmutable();
        $metadata = $base->metadata;
        if ($isNewRecord) {
            $metadata['neverPublished'] = true;
        }
        $metadata['draft'] = [
            'items' => $this->serializer->normalizeItems($nodes),
            'updatedAt' => $now->format(\DateTimeInterface::ATOM),
            'itemCount' => $this->countTreeNodes($nodes),
            'savedBy' => $savedBy,
        ];

        $draftMenu = new MenuDefinition(
            code: $base->code,
            name: $base->name,
            items: $base->items,
            maxDepth: $base->maxDepth,
            locale: $base->locale,
            metadata: $metadata,
            updatedAt: $now,
        );
        $this->storage->save($draftMenu);
        $this->clearExistenceMemoryCache($base->code);
        ++$this->runtimeVersion;

        return $draftMenu;
    }

    private function isPublishedRecord(MenuDefinition $menu): bool
    {
        return ($menu->metadata['neverPublished'] ?? false) !== true;
    }

    /**
     * Resolves the published menu record for storefront rendering, falling back from a localized
     * menu to the global menu (and ignoring unpublished locale draft placeholders).
     */
    private function findPublishedMenu(string $code, ?string $locale): ?MenuDefinition
    {
        $menu = $this->storage->find($code, $locale);
        if ($menu !== null && $this->isPublishedRecord($menu)) {
            return $menu;
        }

        if ($locale !== null) {
            $fallback = $this->storage->find($code, null);
            if ($fallback !== null && $this->isPublishedRecord($fallback)) {
                return $fallback;
            }
        }

        return null;
    }

    /**
     * @return list<MenuItemNode>
     */
    private function getResolvedTree(string $code, ?string $locale, bool &$cacheHit): array
    {
        $memKey = $code . "\0" . ($locale ?? '*');
        if (array_key_exists($memKey, $this->resolvedTreeMemoryCache)) {
            $cacheHit = true;

            return $this->resolvedTreeMemoryCache[$memKey];
        }

        $loader = function () use ($code, $locale, &$cacheHit): array {
            $cacheHit = false;
            $menu = $this->findPublishedMenu($code, $locale);
            if ($menu === null) {
                return [];
            }

            $visibleItems = $this->pruneHidden($menu->items);
            if ($visibleItems === []) {
                return [];
            }

            $expandedItems = $this->expandDynamicNodes($visibleItems, $menu->maxDepth);
            $this->urlResolver->warmUpForTree($expandedItems);
            try {
                return $this->resolveUrls($expandedItems);
            } finally {
                $this->urlResolver->reset();
            }
        };

        if ($this->cache === null || $this->cacheTtl <= 0) {
            return $this->resolvedTreeMemoryCache[$memKey] = $loader();
        }

        $version = $this->getMenuCacheVersion($code);
        $cacheKey = $this->resolvedCacheKey($code, $locale, $version);

        /** @var list<MenuItemNode> $result */
        $result = $this->cache->get($cacheKey, function (ItemInterface $item) use ($loader, $code): array {
            $item->expiresAfter($this->cacheTtl);
            if ($this->cache instanceof TagAwareCacheInterface) {
                $item->tag(['liveux_menu', $this->menuCacheTag($code)]);
            }

            return $loader();
        });

        return $this->resolvedTreeMemoryCache[$memKey] = $result;
    }

    private function getMenuCacheVersion(string $code): string
    {
        if ($this->cache === null) {
            return 'v0';
        }

        /** @var string $version */
        $version = $this->cache->get($this->versionCacheKey($code), function (ItemInterface $item) use ($code): string {
            $item->expiresAfter($this->cacheTtl > 0 ? $this->cacheTtl * 24 : 86400);
            if ($this->cache instanceof TagAwareCacheInterface) {
                $item->tag(['liveux_menu', $this->menuCacheTag($code)]);
            }

            return bin2hex(random_bytes(6));
        });

        return $version;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function pruneHidden(array $nodes): array
    {
        $visible = [];
        foreach ($nodes as $node) {
            if (!$node->visible) {
                continue;
            }

            $children = $node->children !== [] ? $this->pruneHidden($node->children) : [];
            $visible[] = $node->withChildren($children);
        }

        return $visible;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function expandDynamicNodes(array $nodes, int $maxDepth): array
    {
        if ($this->sourceRegistry === null) {
            return $nodes;
        }

        $remainingBudget = self::MAX_DYNAMIC_NODES;

        return $this->expandDynamicLevel($nodes, $maxDepth, 1, $remainingBudget);
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function expandDynamicLevel(array $nodes, int $maxDepth, int $currentDepth, int &$remainingBudget): array
    {
        $expanded = [];
        foreach ($nodes as $node) {
            $manualChildren = $node->children !== []
                ? $this->expandDynamicLevel($node->children, $maxDepth, $currentDepth + 1, $remainingBudget)
                : [];

            $remainingDepth = $maxDepth - $currentDepth;
            if ($remainingDepth > 0 && $remainingBudget > 0 && $node->dynamic && $this->sourceRegistry !== null && $this->sourceRegistry->has($node->type)) {
                $source = $this->sourceRegistry->get($node->type);
                if ($source instanceof DynamicMenuSourceInterface) {
                    try {
                        $rawDynamic = $source->resolveDynamicChildren($node->entityId, $remainingDepth);
                    } catch (\Throwable) {
                        $rawDynamic = [];
                    }
                    $dynamicChildren = $this->clampNodesDepth($rawDynamic, $remainingDepth, $remainingBudget);
                    $mergedChildren = array_merge($dynamicChildren, $manualChildren);
                    $expanded[] = $node->withChildren($mergedChildren);
                    continue;
                }
            }

            $expanded[] = $node->withChildren($manualChildren);
        }

        return $expanded;
    }

    /**
     * Enforces both depth ceiling and total dynamic node budget so a misbehaving source
     * can never violate maxDepth or exhaust memory/cache with unbounded dynamic trees.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function clampNodesDepth(array $nodes, int $maxLevels, int &$remainingBudget): array
    {
        if ($maxLevels <= 0 || $remainingBudget <= 0) {
            return [];
        }

        $clamped = [];
        foreach ($nodes as $node) {
            if (!$node->visible) {
                continue;
            }
            if ($remainingBudget <= 0) {
                break;
            }
            --$remainingBudget;
            $children = ($maxLevels > 1 && $remainingBudget > 0 && $node->children !== [])
                ? $this->clampNodesDepth($node->children, $maxLevels - 1, $remainingBudget)
                : [];
            $clamped[] = $node->withChildren($children);
        }

        return $clamped;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function resolveUrls(array $nodes): array
    {
        $resolved = [];
        foreach ($nodes as $node) {
            if ($node->type === 'divider' || $node->type === 'heading') {
                $children = $node->children !== [] ? $this->resolveUrls($node->children) : [];
                $resolved[] = $node->withResolvedUrl('')->withChildren($children);
                continue;
            }

            $rawUrl = $this->urlResolver->resolve($node);
            // Automatically prune deleted/unpublished entity links so storefronts never render 404 items.
            if ($rawUrl === SourceEntityUrlResolver::UNRESOLVED_SENTINEL) {
                continue;
            }

            $url = $this->sanitizeResolvedUrl($rawUrl);
            $children = $node->children !== [] ? $this->resolveUrls($node->children) : [];
            $resolvedNode = $node->withResolvedUrl($url)->withChildren($children);

            if ($node->syncLabel) {
                $freshLabel = $this->urlResolver->resolveFreshLabel($node);
                if ($freshLabel !== null && $freshLabel !== '') {
                    $resolvedNode = $resolvedNode->withLabel($freshLabel);
                }
            }

            if ($node->syncBadge && $this->urlResolver->isEntityBacked($node)) {
                $freshBadge = $this->urlResolver->resolveFreshBadge($node);
                $resolvedNode = $resolvedNode->withBadge($freshBadge !== null && $freshBadge !== '' ? $freshBadge : null);
            }

            $resolved[] = $resolvedNode;
        }

        return $resolved;
    }

    private function sanitizeResolvedUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || !TreeValidator::isSafeUrl($trimmed)) {
            return '#';
        }

        return $trimmed;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function filterForCurrentUser(array $nodes, \DateTimeImmutable $now): array
    {
        $visible = [];
        foreach ($nodes as $node) {
            if (!$this->securityChecker->canViewNode($node, $now)) {
                continue;
            }

            $children = $node->children !== [] ? $this->filterForCurrentUser($node->children, $now) : [];
            $visible[] = $node->withChildren($children);
        }

        return $visible;
    }

    private function versionCacheKey(string $code): string
    {
        return 'liveux_mb_ver_' . substr(hash('sha256', $code), 0, 24);
    }

    private function menuCacheTag(string $code): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $code);

        return 'liveux_menu_' . (is_string($safe) && $safe !== '' ? $safe : 'default');
    }

    private function resolvedCacheKey(string $code, ?string $locale, string $version): string
    {
        $hash = substr(hash('sha256', $code . "\0" . ($locale ?? '*') . "\0" . $version), 0, 32);

        return 'liveux_mb_tree_' . $hash;
    }

    /**
     * @return array<string, mixed>
     */
    private function appendRevisionSnapshot(MenuDefinition $previous, MenuDefinition $next, ?string $savedBy = null): array
    {
        $metadata = $previous->metadata;
        if ($previous->items === [] || $previous->getItemsHash() === $next->getItemsHash()) {
            return $metadata;
        }

        $existing = isset($metadata['revisions']) && is_array($metadata['revisions']) ? $metadata['revisions'] : [];
        $revisions = [];
        foreach ($existing as $entry) {
            if (is_array($entry)) {
                $revisions[] = $entry;
            }
        }

        $prevAuthor = isset($previous->metadata['lastSavedBy']) && is_string($previous->metadata['lastSavedBy'])
            ? $previous->metadata['lastSavedBy']
            : null;

        array_unshift($revisions, [
            'id' => 'rev_' . bin2hex(random_bytes(5)),
            'savedAt' => ($previous->updatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'savedBy' => $prevAuthor ?? $savedBy,
            'itemCount' => $this->countTreeNodes($previous->items),
            'version' => $previous->getItemsHash(),
            'items' => $this->serializer->normalizeItems($previous->items),
        ]);

        $metadata['revisions'] = array_slice($revisions, 0, self::MAX_REVISIONS);

        return $metadata;
    }

    /**
     * @param list<MenuItemNode>                                   $nodes
     * @param list<string>                                         $broken
     * @param array<string, array{current: string, fresh: string}> $stale
     */
    private function collectNodeHealth(array $nodes, array &$broken, array &$stale): void
    {
        foreach ($nodes as $node) {
            if ($node->entityId !== null && $node->entityId !== '') {
                $resolved = $this->urlResolver->resolve($node);
                if ($resolved === SourceEntityUrlResolver::UNRESOLVED_SENTINEL) {
                    $broken[] = $node->id;
                } else {
                    $freshLabel = $this->urlResolver->resolveFreshLabel($node);
                    if ($freshLabel !== null && $freshLabel !== '' && $freshLabel !== $node->label) {
                        $stale[$node->id] = [
                            'current' => $node->label,
                            'fresh' => $freshLabel,
                        ];
                    }
                }
            }

            if ($node->children !== []) {
                $this->collectNodeHealth($node->children, $broken, $stale);
            }
        }
    }

    /**
     * @param list<MenuItemNode>                                                     $nodes
     * @param list<array{id: string, type: string, entityId: string, label: string}> $brokenItems
     */
    private function collectBrokenItems(array $nodes, array &$brokenItems): void
    {
        foreach ($nodes as $node) {
            if ($node->entityId !== null && $node->entityId !== '') {
                $resolved = $this->urlResolver->resolve($node);
                if ($resolved === SourceEntityUrlResolver::UNRESOLVED_SENTINEL) {
                    $brokenItems[] = [
                        'id' => $node->id,
                        'type' => $node->type,
                        'entityId' => $node->entityId,
                        'label' => $node->label,
                    ];
                }
            }

            if ($node->children !== []) {
                $this->collectBrokenItems($node->children, $brokenItems);
            }
        }
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function cloneNodesWithFreshIds(array $nodes): array
    {
        $cloned = [];
        foreach ($nodes as $node) {
            $cloned[] = new MenuItemNode(
                id: 'item_' . bin2hex(random_bytes(5)),
                type: $node->type,
                label: $node->label,
                url: $node->url,
                route: $node->route,
                routeParams: $node->routeParams,
                entityId: $node->entityId,
                target: $node->target,
                icon: $node->icon,
                badge: $node->badge,
                badgeVariant: $node->badgeVariant,
                cssClass: $node->cssClass,
                visible: $node->visible,
                roles: $node->roles,
                attributes: $node->attributes,
                extra: $node->extra,
                children: $node->children !== [] ? $this->cloneNodesWithFreshIds($node->children) : [],
                visibleFrom: $node->visibleFrom,
                visibleUntil: $node->visibleUntil,
                hideOnMobile: $node->hideOnMobile,
                hideOnDesktop: $node->hideOnDesktop,
                syncLabel: $node->syncLabel,
                dynamic: $node->dynamic,
                syncBadge: $node->syncBadge,
                badgeColor: $node->badgeColor,
                visibilityExpression: $node->visibilityExpression,
            );
        }

        return $cloned;
    }

    /**
     * @param list<MenuItemNode>  $nodes
     * @param array<string, bool> $idsToRemove
     *
     * @return list<MenuItemNode>
     */
    private function removeNodesByIds(array $nodes, array $idsToRemove, int &$removedCount): array
    {
        $kept = [];
        foreach ($nodes as $node) {
            if (isset($idsToRemove[$node->id])) {
                ++$removedCount;
                continue;
            }

            $children = $node->children !== []
                ? $this->removeNodesByIds($node->children, $idsToRemove, $removedCount)
                : [];
            $kept[] = $node->withChildren($children);
        }

        return $kept;
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    public function countTreeNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            ++$count;
            if ($node->children !== []) {
                $count += $this->countTreeNodes($node->children);
            }
        }

        return $count;
    }

    private function hasAnyStoredMenuWithCode(string $code): bool
    {
        if (
            $this->storage instanceof DoctrineDbalMenuStorage
            || $this->storage instanceof JsonFileMenuStorage
            || $this->storage instanceof InMemoryMenuStorage
        ) {
            return $this->storage->hasCode($code);
        }

        foreach ($this->storage->findAll() as $stored) {
            if ($stored->code === $code) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeMenuName(string $name, ?string $fallbackCode = null): string
    {
        $cleaned = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name) ?? $name);
        if ($cleaned === '' && $fallbackCode !== null) {
            $cleaned = ucfirst(str_replace(['-', '_'], ' ', $fallbackCode));
        }

        return mb_substr($cleaned, 0, 180, 'UTF-8');
    }
}
