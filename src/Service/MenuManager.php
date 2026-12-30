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
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

final class MenuManager implements ResetInterface
{
    public const string UNPERSISTED_VERSION = 'absent';
    private const int MAX_REVISIONS = 10;
    private const int MAX_DYNAMIC_NODES = 500;
    private const string GLOBAL_VERSION_KEY = 'liveux_mb_ver_global';

    /** @var array<string, list<MenuItemNode>> */
    private array $resolvedTreeMemoryCache = [];

    /** @var array<string, bool> */
    private array $existenceMemoryCache = [];

    private ?string $globalVersionMemoryCache = null;

    /** @var array<string, string> */
    private array $menuVersionMemoryCache = [];

    /** @var list<\Closure(): void> */
    private array $preReadCallbacks = [];

    private bool $runningPreReadCallbacks = false;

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
        $this->globalVersionMemoryCache = null;
        $this->menuVersionMemoryCache = [];
        ++$this->runtimeVersion;
    }

    public function getRuntimeVersion(): int
    {
        return $this->runtimeVersion;
    }

    /**
     * Registers a lightweight callback invoked before reading/caching resolved menu trees
     * (used by MenuCacheDoctrineListener to flush deferred outer-transaction invalidations after commit).
     *
     * @param \Closure(): void $callback
     */
    public function registerPreReadCallback(\Closure $callback): void
    {
        $this->preReadCallbacks[] = $callback;
    }

    public function getSecurityCacheContextKey(): string
    {
        return $this->securityChecker->getCacheContextKey();
    }

    public function getUrlCacheContextKey(): string
    {
        return $this->resolveCombinedCacheContextState()['key'];
    }

    /**
     * @return array{key: string, cacheable: bool}
     */
    private function resolveCombinedCacheContextState(): array
    {
        $urlState = $this->urlResolver->getCacheContextState();
        $sourceState = $this->sourceRegistry !== null
            ? $this->sourceRegistry->getCacheContextState()
            : ['key' => '', 'cacheable' => true];

        $combinedKey = $sourceState['key'] !== ''
            ? ($urlState['key'] . "\0src:" . $sourceState['key'])
            : $urlState['key'];

        return [
            'key' => $combinedKey,
            'cacheable' => $urlState['cacheable'] && $sourceState['cacheable'],
        ];
    }

    private function runPreReadCallbacks(): void
    {
        if ($this->preReadCallbacks === [] || $this->runningPreReadCallbacks) {
            return;
        }

        $this->runningPreReadCallbacks = true;
        try {
            foreach ($this->preReadCallbacks as $callback) {
                $callback();
            }
        } finally {
            $this->runningPreReadCallbacks = false;
        }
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
        $this->runPreReadCallbacks();

        $memKey = $code . "\0" . ($locale ?? '*');
        if (array_key_exists($memKey, $this->existenceMemoryCache)) {
            return $this->existenceMemoryCache[$memKey];
        }
        $resolvedMemKey = $memKey . "\0" . $this->resolveCombinedCacheContextState()['key'];
        if (isset($this->resolvedTreeMemoryCache[$resolvedMemKey]) && $this->resolvedTreeMemoryCache[$resolvedMemKey] !== []) {
            return $this->existenceMemoryCache[$memKey] = true;
        }

        $loader = fn (): bool => ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage)
            ? $this->storage->hasPublishedMenu($code, $locale)
            : $this->findPublishedMenu($code, $locale) !== null;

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
        return $this->resolveEditorMenu($code, $name, $maxDepth, $locale)['menu'];
    }

    /**
     * Loads an existing menu for the editor or constructs a sibling-aware default definition
     * while reporting whether the target (code, locale) row already exists in storage.
     *
     * @return array{menu: MenuDefinition, persisted: bool}
     */
    public function resolveEditorMenu(string $code, ?string $name = null, int $maxDepth = 4, ?string $locale = null): array
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $existing = $this->storage->find($code, $locale);
        if ($existing !== null) {
            return ['menu' => $existing, 'persisted' => true];
        }

        $inheritedName = $name;
        $inheritedMaxDepth = $maxDepth;
        $sibling = $this->findSiblingLocaleDefaults($code, $locale !== null);
        if ($sibling !== null) {
            $inheritedName ??= $sibling['name'];
            $inheritedMaxDepth = min($maxDepth, max(1, $sibling['maxDepth']));
        }

        return [
            'menu' => new MenuDefinition(
                code: $code,
                name: $inheritedName ?? ucfirst(str_replace(['-', '_'], ' ', $code)),
                items: [],
                maxDepth: $inheritedMaxDepth,
                locale: $locale,
            ),
            'persisted' => false,
        ];
    }

    /**
     * Resolves display name and maxDepth from an existing sibling variant of the same menu code
     * (preferring the global variant, then any persisted locale variant).
     *
     * @return array{name: string, maxDepth: int}|null
     */
    private function findSiblingLocaleDefaults(string $code, bool $checkGlobal): ?array
    {
        if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
            return $this->storage->findFirstSiblingDefaults($code);
        }

        if ($checkGlobal) {
            $global = $this->storage->find($code, null);
            if ($global !== null) {
                return ['name' => $global->name, 'maxDepth' => $global->maxDepth];
            }
        }

        foreach ($this->storage->findAll() as $menu) {
            if ($menu->code === $code) {
                return ['name' => $menu->name, 'maxDepth' => $menu->maxDepth];
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed>       $rawItems
     * @param list<MenuItemNode>|null $denormalizedNodes
     *
     * @param-out list<MenuItemNode>  $denormalizedNodes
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
        ?array &$denormalizedNodes = null,
    ): MenuDefinition {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);
        $nodes = $this->serializer->denormalizeItems($rawItems);

        $saved = $this->persistMenuNodes(
            code: $code,
            nodes: $nodes,
            name: $name,
            maxDepth: $maxDepth,
            locale: $locale,
            expectedVersion: $expectedVersion,
            forceOverwrite: $forceOverwrite,
            asDraft: $asDraft,
            savedBy: $savedBy,
            preserveDraft: $preserveDraft,
            defaultMaxDepth: $defaultMaxDepth,
            maxDepthCeiling: $maxDepthCeiling,
        );
        $denormalizedNodes = $nodes;

        return $saved;
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function persistMenuNodes(
        string $code,
        array $nodes,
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
        $existing = $this->storage->find($code, $locale);
        $this->assertExpectedVersionMatches($existing, $expectedVersion, $forceOverwrite);

        $sanitizedName = $name !== null && trim($name) !== '' ? $this->sanitizeMenuName($name, null) : '';
        $cleanName = $sanitizedName !== '' ? $sanitizedName : null;
        $sibling = ($existing === null && ($cleanName === null || $maxDepth === null))
            ? $this->findSiblingLocaleDefaults($code, $locale !== null)
            : null;
        $fallbackMaxDepth = $sibling !== null
            ? min($defaultMaxDepth, max(1, $sibling['maxDepth']))
            : $defaultMaxDepth;
        $effectiveMaxDepth = $maxDepth ?? ($existing !== null ? $existing->maxDepth : $fallbackMaxDepth);
        if ($maxDepthCeiling !== null) {
            $effectiveMaxDepth = min($maxDepthCeiling, max(1, $effectiveMaxDepth));
        }

        $base = $existing ?? new MenuDefinition(
            code: $code,
            name: $cleanName ?? ($sibling['name'] ?? ucfirst(str_replace(['-', '_'], ' ', $code))),
            items: [],
            maxDepth: $effectiveMaxDepth,
            locale: $locale,
        );

        $actor = $savedBy !== null && trim($savedBy) !== ''
            ? trim($savedBy)
            : $this->securityChecker->getCurrentUserIdentifier();

        if ($asDraft) {
            return $this->saveDraftTree($base, $nodes, $effectiveMaxDepth, $actor, $existing === null);
        }

        $candidate = new MenuDefinition(
            code: $base->code,
            name: $cleanName ?? $base->name,
            items: $nodes,
            maxDepth: $effectiveMaxDepth,
            locale: $locale,
            metadata: $base->metadata,
            updatedAt: new \DateTimeImmutable(),
        );

        $metadata = $this->appendRevisionSnapshot($base, $candidate);
        unset($metadata['neverPublished']);
        if (!$preserveDraft) {
            unset($metadata['draft']);
        }
        if ($actor !== null) {
            $metadata['lastSavedBy'] = $actor;
        } else {
            unset($metadata['lastSavedBy']);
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
        $this->assertExpectedVersionMatches($menu, $expectedVersion, $forceOverwrite);
        if ($menu === null) {
            return null;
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

        try {
            $this->urlResolver->warmUpForTree($nodes);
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

        return $this->persistMenuNodes(
            code: $toCode,
            nodes: $cloned,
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

        if ($finalMenu->code !== $code && $this->hasAnyStoredMenuWithCode($finalMenu->code)) {
            throw new MenuAlreadyExistsException($finalMenu->code);
        }

        if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
            if (!$this->storage->insertIfAbsent($finalMenu)) {
                throw new MenuAlreadyExistsException($finalMenu->code);
            }
        } else {
            $this->storage->save($finalMenu);
        }

        $this->invalidateCache($finalMenu->code, $finalMenu->locale);
        $this->eventDispatcher?->dispatch(new MenuSavedEvent($finalMenu));

        return $finalMenu;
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
        $this->assertExpectedVersionMatches($existing, $expectedVersion, $forceOverwrite);

        $sibling = ($existing === null && $maxDepth === null)
            ? $this->findSiblingLocaleDefaults($code, $locale !== null)
            : null;
        $fallbackMaxDepth = $sibling !== null
            ? min($defaultMaxDepth, max(1, $sibling['maxDepth']))
            : $defaultMaxDepth;
        $effectiveMaxDepth = $maxDepth ?? ($existing !== null ? $existing->maxDepth : $fallbackMaxDepth);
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
        if ($existing === null) {
            // Keep global fallback active and avoid marking a settings-only placeholder as published until items are published.
            $metadata['neverPublished'] = true;
        }
        $actor = $this->securityChecker->getCurrentUserIdentifier();
        if ($actor !== null) {
            $metadata['lastSavedBy'] = $actor;
        } else {
            unset($metadata['lastSavedBy']);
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
     * Derives locale summaries for a menu code from an already-fetched `listMenus()` array
     * to avoid duplicate storage queries and full tree hydrations.
     *
     * @param list<string>                                                                                            $locales
     * @param list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}> $menuList
     *
     * @return list<array{locale: string, itemCount: int, hasDraft: bool}>
     */
    public function deriveLocaleSummaries(string $code, array $locales, array $menuList): array
    {
        $this->validator->assertValidCode($code);

        $byLocale = [];
        foreach ($menuList as $entry) {
            if ($entry['code'] === $code && is_string($entry['locale']) && $entry['locale'] !== '') {
                $byLocale[$entry['locale']] = $entry;
            }
        }

        $summaries = [];
        $seen = [];
        foreach ($locales as $locale) {
            $trimmed = trim($locale);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }
            $this->validator->assertValidLocale($trimmed);
            $seen[$trimmed] = true;
            $matched = $byLocale[$trimmed] ?? null;
            $summaries[] = [
                'locale' => $trimmed,
                'itemCount' => $matched !== null ? $matched['itemCount'] : 0,
                'hasDraft' => $matched !== null && $matched['hasDraft'],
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
        try {
            $menus = ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage)
                ? $this->storage->findAllForInspection(false)
                : $this->storage->findAll();
            $allNodes = [];
            foreach ($menus as $menu) {
                foreach ($menu->items as $node) {
                    $allNodes[] = $node;
                }
            }
            if ($allNodes !== []) {
                $this->urlResolver->warmUpForTree($allNodes);
            }

            foreach ($menus as $menu) {
                if ($menu->items === []) {
                    continue;
                }

                $brokenItems = [];
                $this->collectBrokenItems($menu->items, $brokenItems);

                if ($brokenItems !== []) {
                    $reports[] = [
                        'code' => $menu->code,
                        'locale' => $menu->locale,
                        'brokenItems' => $brokenItems,
                    ];
                }
            }
        } finally {
            $this->urlResolver->reset();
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
            $this->persistMenuNodes(
                code: $menu->code,
                nodes: $cleaned,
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

        $startedAt = $this->profilerRecorder !== null ? hrtime(true) : 0;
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
        $this->normalizeLocale($locale);

        $prefix = $code . "\0";
        foreach (array_keys($this->resolvedTreeMemoryCache) as $memKey) {
            if (str_starts_with($memKey, $prefix)) {
                unset($this->resolvedTreeMemoryCache[$memKey]);
            }
        }
        $this->clearExistenceMemoryCache($code);
        unset($this->menuVersionMemoryCache[$code]);
        ++$this->runtimeVersion;

        if ($this->cache === null) {
            return;
        }

        if ($this->cache instanceof TagAwareCacheInterface) {
            $this->cache->invalidateTags([$this->menuCacheTag($code)]);
        }

        $rotated = $this->rotateVersionKey($this->versionCacheKey($code));
        if ($rotated !== null) {
            $this->menuVersionMemoryCache[$code] = $rotated;
        }
    }

    /**
     * Invalidates cache entries for every stored menu in O(1) (0 SQL queries, 0 disk reads),
     * including negative existence caches and deleted menu entries.
     */
    public function invalidateAllCaches(): void
    {
        $this->reset();

        if ($this->cache === null) {
            return;
        }

        if ($this->cache instanceof TagAwareCacheInterface) {
            $this->cache->invalidateTags(['liveux_menu']);
        }

        $rotated = $this->rotateVersionKey(self::GLOBAL_VERSION_KEY);
        if ($rotated !== null) {
            $this->globalVersionMemoryCache = $rotated;
        }
    }

    public function isCacheEnabled(): bool
    {
        return $this->cache !== null && $this->cacheTtl > 0;
    }

    /**
     * Returns a compact, security- and schedule-aware ETag token for HTTP caching / ESI fragment keys.
     */
    public function getMenuEtag(string $code, ?string $locale = null, bool $varyBySecurity = true): string
    {
        $this->validator->assertValidCode($code);
        $locale = $this->normalizeLocale($locale);

        $cacheHit = true;
        $resolvedTree = $this->getResolvedTree($code, $locale, $cacheHit);
        $now = new \DateTimeImmutable();
        $effectiveItems = $varyBySecurity
            ? $this->filterForCurrentUser($resolvedTree, $now)
            : $this->filterBySchedule($resolvedTree, $now);

        $versionToken = ($this->cache !== null && $this->cacheTtl > 0) ? $this->getMenuCacheVersion($code) : '';
        $contextKey = $this->resolveCombinedCacheContextState()['key'];
        $securityContext = $varyBySecurity ? $this->securityChecker->getStableCacheContextKey() : 'public';
        $payload = json_encode(
            $effectiveItems,
            \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR,
        );

        return 'lmb-' . substr(hash('sha256', $code . "\0" . ($locale ?? '*') . "\0" . $versionToken . "\0" . $contextKey . "\0" . $securityContext . "\0" . $payload), 0, 16);
    }

    private function normalizeLocale(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }

        $trimmed = trim($locale);
        if ($trimmed === '') {
            return null;
        }

        $this->validator->assertValidLocale($trimmed);

        return $trimmed;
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
        if (preg_match('//u', $menu->name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $menu->name) === 1) {
            throw new InvalidMenuTreeException('Menu name contains malformed UTF-8 or invalid control characters.');
        }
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
        $this->validator->assertValidCode($base->code);
        $this->validator->assertValidLocale($base->locale);
        if (preg_match('//u', $base->name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $base->name) === 1) {
            throw new InvalidMenuTreeException('Menu name contains malformed UTF-8 or invalid control characters.');
        }
        $storedMaxDepth = min(10, max(1, $base->maxDepth));
        $effectiveMaxDepth = $isNewRecord ? min(10, max(1, $maxDepth)) : min($storedMaxDepth, max(1, $maxDepth));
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
            maxDepth: $storedMaxDepth,
            locale: $base->locale,
            metadata: $metadata,
            updatedAt: $now,
        );
        $this->storage->save($draftMenu);
        $this->clearExistenceMemoryCache($base->code);
        ++$this->runtimeVersion;

        return $draftMenu;
    }

    private function assertExpectedVersionMatches(?MenuDefinition $existing, ?string $expectedVersion, bool $forceOverwrite): void
    {
        if ($forceOverwrite || $expectedVersion === null || $expectedVersion === '') {
            return;
        }

        $actualVersion = $existing !== null ? $existing->getVersionHash() : self::UNPERSISTED_VERSION;
        if ($actualVersion !== $expectedVersion) {
            throw new MenuVersionConflictException($actualVersion);
        }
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
        if ($this->storage instanceof DoctrineDbalMenuStorage || $this->storage instanceof JsonFileMenuStorage) {
            return $this->storage->findPublishedForRender($code, $locale);
        }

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
        $this->runPreReadCallbacks();
        $ctxState = $this->resolveCombinedCacheContextState();
        $memKey = $code . "\0" . ($locale ?? '*') . "\0" . $ctxState['key']
            . (!$ctxState['cacheable'] ? ("\0sec:" . $this->securityChecker->getCacheContextKey()) : '');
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

            // Resolve static items first so deleted dynamic parents are pruned before querying dynamic children,
            // and keep expandDynamicNodes inside the finally reset block so any route/entity lookups are cleared.
            try {
                $this->urlResolver->warmUpForTree($visibleItems);
                $resolvedStatic = $this->resolveUrls($visibleItems);

                return $this->expandDynamicNodes($resolvedStatic, $menu->maxDepth);
            } finally {
                $this->urlResolver->reset();
            }
        };

        if ($this->cache === null || $this->cacheTtl <= 0 || !$ctxState['cacheable']) {
            return $this->resolvedTreeMemoryCache[$memKey] = $loader();
        }

        $version = $this->getMenuCacheVersion($code);
        $cacheKey = $this->resolvedCacheKey($code, $locale, $version, $ctxState['key']);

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

        $versionTtl = $this->versionTtl();
        if ($this->globalVersionMemoryCache === null) {
            /** @var string $globalVersion */
            $globalVersion = $this->cache->get(self::GLOBAL_VERSION_KEY, static function (ItemInterface $item) use ($versionTtl): string {
                $item->expiresAfter($versionTtl);

                return bin2hex(random_bytes(6));
            }, 0.0);
            $this->globalVersionMemoryCache = $globalVersion;
        }

        if (!isset($this->menuVersionMemoryCache[$code])) {
            /** @var string $version */
            $version = $this->cache->get($this->versionCacheKey($code), static function (ItemInterface $item) use ($versionTtl): string {
                $item->expiresAfter($versionTtl);

                return bin2hex(random_bytes(6));
            }, 0.0);
            $this->menuVersionMemoryCache[$code] = $version;
        }

        return $this->globalVersionMemoryCache . ':' . $this->menuVersionMemoryCache[$code];
    }

    private function versionTtl(): int
    {
        if ($this->cacheTtl <= 0) {
            return 86400;
        }

        return min(86400 * 30, $this->cacheTtl > 108000 ? 86400 * 30 : $this->cacheTtl * 24);
    }

    /**
     * Atomically replaces a version key when backed by PSR-6 so concurrent workers immediately
     * converge on one fresh token instead of racing on a deleted key; falls back to delete().
     */
    private function rotateVersionKey(string $key): ?string
    {
        if ($this->cache instanceof CacheItemPoolInterface) {
            $newToken = bin2hex(random_bytes(6));
            $item = $this->cache->getItem($key);
            $item->set($newToken);
            $item->expiresAfter($this->versionTtl());
            if ($this->cache->save($item)) {
                return $newToken;
            }
        }

        $this->cache?->delete($key);

        return null;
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
            $visible[] = $children === $node->children ? $node : $node->withChildren($children);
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

        $safeMaxDepth = min(10, max(1, $maxDepth));
        $remainingBudget = self::MAX_DYNAMIC_NODES;
        $scanBudget = self::MAX_DYNAMIC_NODES * 2;

        return $this->expandDynamicLevel($nodes, $safeMaxDepth, 1, $remainingBudget, $scanBudget);
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function expandDynamicLevel(array $nodes, int $maxDepth, int $currentDepth, int &$remainingBudget, int &$scanBudget): array
    {
        $expanded = [];
        foreach ($nodes as $node) {
            $manualChildren = $node->children !== []
                ? $this->expandDynamicLevel($node->children, $maxDepth, $currentDepth + 1, $remainingBudget, $scanBudget)
                : [];

            $remainingDepth = $maxDepth - $currentDepth;
            if ($remainingDepth > 0 && $remainingBudget > 0 && $scanBudget > 0 && $node->dynamic && $this->sourceRegistry !== null && $this->sourceRegistry->has($node->type)) {
                $source = $this->sourceRegistry->get($node->type);
                if ($source instanceof DynamicMenuSourceInterface) {
                    try {
                        $rawDynamic = $source->resolveDynamicChildren($node->entityId, $remainingDepth);
                    } catch (\Throwable) {
                        $rawDynamic = [];
                    }
                    $nodesToWarm = [];
                    $warmedNodeIds = [];
                    $warmBudget = $scanBudget;
                    $this->collectDynamicNodesNeedingResolution($rawDynamic, $remainingDepth, $warmBudget, $nodesToWarm, $warmedNodeIds);
                    if ($nodesToWarm !== []) {
                        $this->urlResolver->warmUpForTree($nodesToWarm);
                    }
                    $dynamicChildren = $this->clampNodesDepth($rawDynamic, $remainingDepth, $remainingBudget, $scanBudget, $warmedNodeIds);
                    $mergedChildren = array_merge($dynamicChildren, $manualChildren);
                    $expanded[] = $mergedChildren === $node->children ? $node : $node->withChildren($mergedChildren);
                    continue;
                }
            }

            $expanded[] = $manualChildren === $node->children ? $node : $node->withChildren($manualChildren);
        }

        return $expanded;
    }

    /**
     * Collects dynamic nodes that lack an explicit URL and reference an entity ID so they can
     * be batch-warmed in one query instead of triggering per-node N+1 queries.
     *
     * @param list<MenuItemNode> $nodes
     * @param list<MenuItemNode> $collector
     * @param array<int, true>   $warmedNodeIds
     */
    private function collectDynamicNodesNeedingResolution(
        array $nodes,
        int $maxLevels,
        int &$remainingBudget,
        array &$collector,
        array &$warmedNodeIds,
    ): void {
        if ($maxLevels <= 0 || $remainingBudget <= 0) {
            return;
        }

        foreach ($nodes as $node) {
            if (!$node->visible) {
                continue;
            }
            if ($remainingBudget <= 0) {
                break;
            }
            --$remainingBudget;
            if ($this->needsEntityWarmup($node)) {
                $warmedNodeIds[spl_object_id($node)] = true;
                $collector[] = $node->children === [] ? $node : $node->withChildren([]);
            }
            if ($maxLevels > 1 && $remainingBudget > 0 && $node->type !== 'divider' && $node->children !== []) {
                $this->collectDynamicNodesNeedingResolution($node->children, $maxLevels - 1, $remainingBudget, $collector, $warmedNodeIds);
            }
        }
    }

    private function needsEntityWarmup(MenuItemNode $node): bool
    {
        return $node->type !== 'divider'
            && $node->type !== 'heading'
            && $node->url === ''
            && $node->entityId !== null
            && $node->entityId !== '';
    }

    /**
     * Batch-warms remaining visible sibling nodes at the current level up to $scanBudget
     * whenever pre-order warmup stopped early due to skipped unresolved subtrees.
     *
     * @param list<MenuItemNode> $nodes
     * @param array<int, true>   $warmedNodeIds
     */
    private function warmRemainingLevelSlice(array $nodes, int $startIndex, int $scanBudget, array &$warmedNodeIds): void
    {
        if ($scanBudget <= 0) {
            return;
        }

        $sliceToWarm = [];
        $limit = $scanBudget;
        $count = \count($nodes);
        for ($i = $startIndex; $i < $count && $limit > 0; ++$i) {
            $candidate = $nodes[$i];
            if (!$candidate->visible) {
                continue;
            }
            --$limit;
            $oid = spl_object_id($candidate);
            if (!isset($warmedNodeIds[$oid]) && $this->needsEntityWarmup($candidate)) {
                $warmedNodeIds[$oid] = true;
                $sliceToWarm[] = $candidate->children === [] ? $candidate : $candidate->withChildren([]);
            }
        }

        if ($sliceToWarm !== []) {
            $this->urlResolver->warmUpForTree($sliceToWarm);
        }
    }

    /**
     * Enforces depth ceiling, emitted dynamic node budget, and total candidate scan budget so a
     * misbehaving source can never trigger N+1 SQL queries or exhaust memory/CPU with unresolved trees.
     *
     * @param list<MenuItemNode> $nodes
     * @param array<int, true>   $warmedNodeIds
     *
     * @return list<MenuItemNode>
     */
    private function clampNodesDepth(
        array $nodes,
        int $maxLevels,
        int &$remainingBudget,
        int &$scanBudget,
        array &$warmedNodeIds,
    ): array {
        if ($maxLevels <= 0 || $remainingBudget <= 0 || $scanBudget <= 0) {
            return [];
        }

        $clamped = [];
        foreach ($nodes as $index => $node) {
            if (!$node->visible) {
                continue;
            }
            if ($remainingBudget <= 0 || $scanBudget <= 0) {
                break;
            }

            if ($this->needsEntityWarmup($node) && !isset($warmedNodeIds[spl_object_id($node)])) {
                $this->warmRemainingLevelSlice($nodes, $index, $scanBudget, $warmedNodeIds);
            }
            --$scanBudget;

            if ($node->type === 'divider' || $node->type === 'heading') {
                $sanitizedUrl = '';
                $resolvedViaResolver = false;
            } else {
                $resolvedViaResolver = $node->url === '';
                $rawUrl = $resolvedViaResolver ? $this->urlResolver->resolve($node) : $node->url;
                if ($rawUrl === SourceEntityUrlResolver::UNRESOLVED_SENTINEL) {
                    continue;
                }
                $sanitizedUrl = $this->sanitizeResolvedUrl($rawUrl);
            }

            --$remainingBudget;
            $children = ($maxLevels > 1 && $remainingBudget > 0 && $scanBudget > 0 && $node->type !== 'divider' && $node->children !== [])
                ? $this->clampNodesDepth($node->children, $maxLevels - 1, $remainingBudget, $scanBudget, $warmedNodeIds)
                : [];
            $resolvedNode = $sanitizedUrl === $node->url ? $node : $node->withResolvedUrl($sanitizedUrl);
            if ($children !== $resolvedNode->children) {
                $resolvedNode = $resolvedNode->withChildren($children);
            }
            if ($resolvedViaResolver && $node->syncLabel) {
                $freshLabel = $this->sanitizeSyncedText($this->urlResolver->resolveFreshLabel($node), 255);
                if ($freshLabel !== null && $freshLabel !== $resolvedNode->label) {
                    $resolvedNode = $resolvedNode->withLabel($freshLabel);
                }
            }
            if ($resolvedViaResolver && $node->syncBadge && $this->urlResolver->isEntityBacked($node)) {
                $freshBadge = $this->sanitizeSyncedText($this->urlResolver->resolveFreshBadge($node), 64);
                if ($freshBadge !== $resolvedNode->badge) {
                    $resolvedNode = $resolvedNode->withBadge($freshBadge);
                }
            }
            $clamped[] = $this->sanitizeDynamicNode($resolvedNode);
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
                $children = ($node->type !== 'divider' && $node->children !== []) ? $this->resolveUrls($node->children) : [];
                $resolvedNode = $node->url === '' ? $node : $node->withResolvedUrl('');
                if ($children !== $resolvedNode->children) {
                    $resolvedNode = $resolvedNode->withChildren($children);
                }
                $resolved[] = $resolvedNode;
                continue;
            }

            $rawUrl = $this->urlResolver->resolve($node);
            // Automatically prune deleted/unpublished entity links so storefronts never render 404 items.
            if ($rawUrl === SourceEntityUrlResolver::UNRESOLVED_SENTINEL) {
                continue;
            }

            $url = $this->sanitizeResolvedUrl($rawUrl);
            $children = $node->children !== [] ? $this->resolveUrls($node->children) : [];
            $resolvedNode = $url === $node->url ? $node : $node->withResolvedUrl($url);
            if ($children !== $resolvedNode->children) {
                $resolvedNode = $resolvedNode->withChildren($children);
            }

            if ($node->syncLabel) {
                $freshLabel = $this->sanitizeSyncedText($this->urlResolver->resolveFreshLabel($node), 255);
                if ($freshLabel !== null && $freshLabel !== $resolvedNode->label) {
                    $resolvedNode = $resolvedNode->withLabel($freshLabel);
                }
            }

            if ($node->syncBadge && $this->urlResolver->isEntityBacked($node)) {
                $freshBadge = $this->sanitizeSyncedText($this->urlResolver->resolveFreshBadge($node), 64);
                if ($freshBadge !== $resolvedNode->badge) {
                    $resolvedNode = $resolvedNode->withBadge($freshBadge);
                }
            }

            $resolved[] = $resolvedNode;
        }

        return $resolved;
    }

    private function sanitizeSyncedText(?string $raw, int $maxLength): ?string
    {
        if ($raw === null) {
            return null;
        }
        $utf8 = preg_match('//u', $raw) === 1 ? $raw : mb_scrub($raw, 'UTF-8');
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8) ?? $utf8);
        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }

    /**
     * Sanitizes a MenuItemNode produced at runtime by a third-party dynamic or hierarchical source plugin,
     * preserving the exact instance with zero allocation when all fields already conform to bundle invariants.
     */
    public function sanitizePluginNode(MenuItemNode $node, bool $sanitizeUrl = false): MenuItemNode
    {
        $safeId = preg_match('/^[a-zA-Z0-9_.:-]{1,100}\z/', $node->id) === 1
            ? $node->id
            : 'dyn_' . bin2hex(random_bytes(6));
        $safeType = preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $node->type) === 1 ? $node->type : 'custom';
        $safeUrl = $this->resolveSafePluginUrl($node->url, $safeType, $sanitizeUrl);
        $safeRoute = ($node->route !== null && $node->route !== '' && preg_match('/^[a-zA-Z0-9_.\-:]{1,128}\z/', $node->route) === 1)
            ? $node->route
            : null;
        $safeRouteParams = self::sanitizeDynamicRouteParams($node->routeParams);
        $safeEntityId = self::sanitizePluginEntityId($node->entityId);
        $safeTarget = in_array($node->target, ['_self', '_blank', '_parent', '_top'], true) ? $node->target : '_self';
        $safeVariant = in_array($node->badgeVariant, ['new', 'promo', 'info', 'warning', 'neutral', 'dark', 'custom'], true)
            ? $node->badgeVariant
            : 'new';
        $safeBadgeColor = ($node->badgeColor !== null && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', $node->badgeColor) === 1)
            ? $node->badgeColor
            : null;
        $safeCss = ($node->cssClass !== '' && mb_strlen($node->cssClass, 'UTF-8') <= 255 && preg_match('/^[a-zA-Z0-9_\- :\/\[\]]+\z/', $node->cssClass) === 1)
            ? $node->cssClass
            : '';
        $safeIcon = ($node->icon !== null && $node->icon !== '' && mb_strlen($node->icon, 'UTF-8') <= 100 && !str_contains($node->icon, '..') && preg_match('/^[a-zA-Z0-9:_\- \.]+\z/', $node->icon) === 1)
            ? $node->icon
            : null;
        $safeLabel = $safeType === 'divider'
            ? ''
            : ($this->sanitizeSyncedText($node->label, 255) ?? $safeId);
        $safeBadge = $this->sanitizeSyncedText($node->badge, 64);
        $safeRoles = self::sanitizeDynamicRoles($node->roles);
        $safeAttrs = self::sanitizeDynamicAttributes($node->attributes);
        $safeExtra = self::sanitizeDynamicExtra($node->extra);
        $safeVisibleFrom = self::sanitizeOptionalInlineString($node->visibleFrom, 64, true);
        $safeVisibleUntil = self::sanitizeOptionalInlineString($node->visibleUntil, 64, true);
        $safeVisibilityExpr = self::sanitizeOptionalInlineString($node->visibilityExpression, 255, false);

        if (
            $safeId === $node->id
            && $safeType === $node->type
            && $safeUrl === $node->url
            && $safeRoute === $node->route
            && $safeRouteParams === $node->routeParams
            && $safeEntityId === $node->entityId
            && $safeTarget === $node->target
            && $safeVariant === $node->badgeVariant
            && $safeBadgeColor === $node->badgeColor
            && $safeCss === $node->cssClass
            && $safeIcon === $node->icon
            && $safeLabel === $node->label
            && $safeBadge === $node->badge
            && $safeRoles === $node->roles
            && $safeAttrs === $node->attributes
            && $safeExtra === $node->extra
            && $safeVisibleFrom === $node->visibleFrom
            && $safeVisibleUntil === $node->visibleUntil
            && $safeVisibilityExpr === $node->visibilityExpression
        ) {
            return $node;
        }

        return new MenuItemNode(
            id: $safeId,
            type: $safeType,
            label: $safeLabel,
            url: $safeUrl,
            route: $safeRoute,
            routeParams: $safeRouteParams,
            entityId: $safeEntityId,
            target: $safeTarget,
            icon: $safeIcon,
            badge: $safeBadge,
            badgeVariant: $safeVariant,
            cssClass: $safeCss,
            visible: $node->visible,
            roles: $safeRoles,
            attributes: $safeAttrs,
            extra: $safeExtra,
            children: $node->children,
            visibleFrom: $safeVisibleFrom,
            visibleUntil: $safeVisibleUntil,
            hideOnMobile: $node->hideOnMobile,
            hideOnDesktop: $node->hideOnDesktop,
            syncLabel: $node->syncLabel,
            dynamic: $node->dynamic,
            syncBadge: $node->syncBadge,
            badgeColor: $safeBadgeColor,
            visibilityExpression: $safeVisibilityExpr,
        );
    }

    private function sanitizeDynamicNode(MenuItemNode $node): MenuItemNode
    {
        return $this->sanitizePluginNode($node, false);
    }

    private function resolveSafePluginUrl(string $rawUrl, string $safeType, bool $sanitizeUrl): string
    {
        if ($safeType === 'divider' || $safeType === 'heading') {
            return '';
        }
        if (!$sanitizeUrl) {
            return $rawUrl;
        }

        $trimmed = trim($rawUrl);
        if (
            $trimmed === ''
            || mb_strlen($trimmed, 'UTF-8') > TreeValidator::MAX_URL_LENGTH
            || !TreeValidator::isSafeUrl($trimmed)
        ) {
            return '';
        }

        return $trimmed;
    }

    private static function sanitizePluginEntityId(?string $entityId): ?string
    {
        if ($entityId === null || $entityId === '') {
            return null;
        }
        if (
            preg_match('//u', $entityId) !== 1
            || mb_strlen($entityId, 'UTF-8') > 128
            || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $entityId) === 1
            || trim($entityId) === '.'
            || trim($entityId) === '..'
        ) {
            return null;
        }

        return $entityId;
    }

    private static function sanitizeOptionalInlineString(?string $value, int $maxChars, bool $strictSingleLine): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $controlPattern = $strictSingleLine ? '/[\x00-\x1F\x7F]/' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';
        if (
            preg_match('//u', $value) !== 1
            || mb_strlen($value, 'UTF-8') > $maxChars
            || preg_match($controlPattern, $value) === 1
        ) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private static function sanitizeDynamicRoles(array $roles): array
    {
        if ($roles === []) {
            return [];
        }

        $safe = [];
        foreach ($roles as $role) {
            if (count($safe) >= 20) {
                break;
            }
            $normalized = strtoupper(trim($role));
            if (preg_match('/^[A-Z][A-Z0-9_]{1,63}\z/', $normalized) === 1) {
                $safe[$normalized] = $normalized;
            }
        }

        return array_values($safe);
    }

    /**
     * @param array<string, mixed> $routeParams
     *
     * @return array<string, mixed>
     */
    private static function sanitizeDynamicRouteParams(array $routeParams): array
    {
        if ($routeParams === []) {
            return [];
        }

        $safe = [];
        foreach ($routeParams as $rawKey => $rawVal) {
            if (count($safe) >= 20) {
                break;
            }
            $key = (string) $rawKey;
            if (!self::isSafePluginMapKey($key)) {
                continue;
            }
            if ($rawVal === null || is_bool($rawVal) || is_int($rawVal) || (is_float($rawVal) && is_finite($rawVal))) {
                $safe[$key] = $rawVal;
                continue;
            }
            if (
                is_string($rawVal)
                && preg_match('//u', $rawVal) === 1
                && mb_strlen($rawVal, 'UTF-8') <= 255
                && preg_match('/[\x00-\x1F\x7F]/', $rawVal) !== 1
            ) {
                $safe[$key] = $rawVal;
            }
        }

        return $safe;
    }

    private static function isSafePluginMapKey(string $key): bool
    {
        return $key !== ''
            && preg_match('//u', $key) === 1
            && mb_strlen($key, 'UTF-8') <= 64
            && !in_array(strtolower($key), ['__proto__', 'constructor', 'prototype'], true)
            && preg_match('/[\x00-\x1F\x7F]/', $key) !== 1;
    }

    /**
     * @param array<string, string> $attributes
     *
     * @return array<string, string>
     */
    private static function sanitizeDynamicAttributes(array $attributes): array
    {
        if ($attributes === []) {
            return [];
        }

        $safe = [];
        foreach ($attributes as $rawKey => $rawVal) {
            if (count($safe) >= 20) {
                break;
            }
            $lower = strtolower((string) $rawKey);
            $allowed = preg_match('/^(?:data-|aria-)[a-z0-9\-]{1,58}\z/', $lower) === 1
                || in_array($lower, ['title', 'id', 'rel', 'download', 'hreflang', 'role', 'tabindex'], true);
            if (
                !$allowed
                || preg_match('//u', $rawVal) !== 1
                || mb_strlen($rawVal, 'UTF-8') > 512
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $rawVal) === 1
            ) {
                continue;
            }
            $safe[$lower] = $rawVal;
        }

        return $safe;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function sanitizeDynamicExtra(array $extra): array
    {
        if ($extra === []) {
            return [];
        }

        $clean = [];
        foreach ($extra as $rawKey => $rawVal) {
            if (count($clean) >= 30) {
                break;
            }
            $key = (string) $rawKey;
            if (!self::isSafePluginMapKey($key)) {
                continue;
            }
            if ($key === 'bannerUrl' || $key === 'bannerImage') {
                if (!is_string($rawVal)) {
                    continue;
                }
                $trimmedUrl = trim($rawVal);
                $isBannerLink = $key === 'bannerUrl';
                if (
                    mb_strlen($trimmedUrl, 'UTF-8') <= TreeValidator::MAX_URL_LENGTH
                    && TreeValidator::isSafeUrl($trimmedUrl, $isBannerLink, $isBannerLink)
                ) {
                    $clean[$key] = $trimmedUrl;
                }
                continue;
            }
            if ($rawVal === null || is_bool($rawVal) || is_int($rawVal) || (is_float($rawVal) && is_finite($rawVal))) {
                $clean[$key] = $rawVal;
                continue;
            }
            if (
                is_string($rawVal)
                && preg_match('//u', $rawVal) === 1
                && mb_strlen($rawVal, 'UTF-8') <= 4096
                && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $rawVal) !== 1
            ) {
                $clean[$key] = $rawVal;
            }
        }

        return $clean;
    }

    private function sanitizeResolvedUrl(string $url): string
    {
        $trimmed = trim($url);
        if (
            $trimmed === ''
            || $trimmed === SourceEntityUrlResolver::UNRESOLVED_SENTINEL
            || mb_strlen($trimmed, 'UTF-8') > TreeValidator::MAX_URL_LENGTH
            || !TreeValidator::isSafeUrl($trimmed)
        ) {
            return '#';
        }

        return $trimmed;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function filterBySchedule(array $nodes, \DateTimeImmutable $now): array
    {
        $visible = [];
        foreach ($nodes as $node) {
            if (!$this->securityChecker->isNodeWithinSchedule($node, $now)) {
                continue;
            }
            $children = $node->children !== [] ? $this->filterBySchedule($node->children, $now) : [];
            $visible[] = $children === $node->children ? $node : $node->withChildren($children);
        }

        return $visible;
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
            $visible[] = $children === $node->children ? $node : $node->withChildren($children);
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

    private function resolvedCacheKey(string $code, ?string $locale, string $version, string $contextKey = ''): string
    {
        $hash = substr(hash('sha256', $code . "\0" . ($locale ?? '*') . "\0" . $version . "\0" . $contextKey), 0, 32);

        return 'liveux_mb_tree_' . $hash;
    }

    /**
     * @return array<string, mixed>
     */
    private function appendRevisionSnapshot(MenuDefinition $previous, MenuDefinition $next): array
    {
        $metadata = $previous->metadata;
        if ($previous->items === []) {
            return $metadata;
        }

        $jsonFlags = \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;
        $prevItemsJson = json_encode($previous->items, $jsonFlags);
        if ($prevItemsJson === json_encode($next->items, $jsonFlags)) {
            return $metadata;
        }

        $previousNormalized = $this->serializer->normalizeItems($previous->items);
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
            'savedBy' => $prevAuthor,
            'itemCount' => $this->countTreeNodes($previous->items),
            'version' => substr(hash('sha256', $prevItemsJson), 0, 16),
            'items' => $previousNormalized,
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
            if ($this->urlResolver->isEntityBacked($node)) {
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
            if ($node->entityId !== null && $node->entityId !== '' && $this->urlResolver->isEntityBacked($node)) {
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
            $kept[] = $children === $node->children ? $node : $node->withChildren($children);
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
        $utf8Clean = preg_match('//u', $name) === 1 ? $name : mb_scrub($name, 'UTF-8');
        $cleaned = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8Clean) ?? $utf8Clean);
        if ($cleaned === '' && $fallbackCode !== null) {
            $cleaned = ucfirst(str_replace(['-', '_'], ' ', $fallbackCode));
        }

        return mb_substr($cleaned, 0, 180, 'UTF-8');
    }
}
