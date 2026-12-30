<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Controller;

use LiveUX\MenuBuilderBundle\Bridge\UxIcons\IconNameHelper;
use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Exception\MenuAlreadyExistsException;
use LiveUX\MenuBuilderBundle\Exception\MenuVersionConflictException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class MenuBuilderApiController
{
    public const string CSRF_TOKEN_ID = 'liveux_menu_builder_save';
    private const int MAX_PAYLOAD_BYTES = 524288; // 512 KB
    private const int MAX_QUERY_LENGTH = 120;
    private const int MAX_PAGE = 1000;
    private const int MAX_PLUGIN_RESULT_NODES = 500;

    private int $configuredMaxDepth;

    public function __construct(
        private MenuManager $menuManager,
        private MenuSourceRegistry $sourceRegistry,
        private MenuSecurityChecker $securityChecker,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
        int $configuredMaxDepth = 4,
        private ?IconProviderInterface $iconProvider = null,
        private bool $allowMenuManagement = true,
    ) {
        $this->configuredMaxDepth = min(10, max(1, $configuredMaxDepth));
    }

    public function searchSource(string $source, Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if (!$this->isValidSourceKey($source)) {
            return $this->jsonNoStore(['error' => 'Invalid menu source key.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $rawQuery = $this->readQueryString($request, 'q');
        $cleanQuery = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawQuery) ?? $rawQuery;
        $query = mb_substr(trim($cleanQuery), 0, self::MAX_QUERY_LENGTH, 'UTF-8');
        $page = min(self::MAX_PAGE, max(1, $this->readQueryInt($request, 'page', 1)));
        $limit = min(50, max(1, $this->readQueryInt($request, 'limit', 20)));

        try {
            $result = $this->sourceRegistry->get($source)->search($query, $page, $limit);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        if (count($result->items) > $limit) {
            $result = new MenuSourceResult(
                items: array_slice($result->items, 0, $limit),
                page: min(self::MAX_PAGE, max(1, $result->page)),
                limit: $limit,
                hasMore: true,
                total: $result->total,
            );
        }

        return $this->jsonNoStore($result->jsonSerialize());
    }

    public function resolveSubtree(string $source, string $entityId, Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if (!$this->isValidSourceKey($source)) {
            return $this->jsonNoStore(['error' => 'Invalid menu source key.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $trimmedEntityId = trim($entityId);
        if (!$this->isValidEntityId($trimmedEntityId)) {
            return $this->jsonNoStore(['error' => 'Invalid entity identifier.'], Response::HTTP_BAD_REQUEST);
        }

        $instance = $this->sourceRegistry->get($source);
        if (!$instance instanceof HierarchicalMenuSourceInterface) {
            return $this->jsonNoStore(['error' => sprintf('Source "%s" does not support hierarchical subtrees.', $source)], Response::HTTP_BAD_REQUEST);
        }

        $requestedDepth = $this->readQueryInt($request, 'maxDepth', $this->configuredMaxDepth);
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        try {
            $rawNodes = $instance->resolveSubtree($trimmedEntityId, $safeMaxDepth);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $budget = self::MAX_PLUGIN_RESULT_NODES;
        $nodes = $this->clampPluginNodes($rawNodes, $safeMaxDepth, $budget);
        $iconMeta = $this->buildNodeIconMeta($nodes);

        return $this->jsonNoStore([
            'items' => $nodes,
            'iconSvgs' => (object) $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
        ]);
    }

    public function resolveDynamic(string $source, Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if (!$this->isValidSourceKey($source)) {
            return $this->jsonNoStore(['error' => 'Invalid menu source key.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $instance = $this->sourceRegistry->get($source);
        if (!$instance instanceof DynamicMenuSourceInterface) {
            return $this->jsonNoStore(['error' => sprintf('Source "%s" does not support dynamic children.', $source)], Response::HTTP_BAD_REQUEST);
        }

        $rawParent = $this->readQueryString($request, 'parentId');
        if ($rawParent !== '' && !$this->isValidEntityId($rawParent)) {
            return $this->jsonNoStore(['error' => 'Invalid parent identifier.'], Response::HTTP_BAD_REQUEST);
        }
        $parentId = $rawParent !== '' ? $rawParent : null;
        $requestedDepth = $this->readQueryInt($request, 'maxDepth', $this->configuredMaxDepth);
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        try {
            $rawNodes = $instance->resolveDynamicChildren($parentId, $safeMaxDepth);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        $budget = self::MAX_PLUGIN_RESULT_NODES;
        $nodes = $this->clampPluginNodes($rawNodes, $safeMaxDepth, $budget);
        $iconMeta = $this->buildNodeIconMeta($nodes);

        return $this->jsonNoStore([
            'items' => $nodes,
            'iconSvgs' => (object) $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $guardError = $this->guardMutationRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $code = isset($payload['code']) && is_string($payload['code']) ? trim($payload['code']) : '';
        if ($code === '') {
            return $this->jsonNoStore(['error' => 'Menu code is required.'], Response::HTTP_BAD_REQUEST);
        }

        $locale = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'locale', $locale, true, 16)) !== null) {
            return $fieldError;
        }

        $expectedVersion = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'expectedVersion', $expectedVersion, false, 64)) !== null) {
            return $fieldError;
        }
        $forceOverwrite = ($payload['forceOverwrite'] ?? false) === true;

        if (($payload['discardDraft'] ?? false) === true) {
            try {
                $discarded = $this->menuManager->discardDraft($code, $locale, $expectedVersion, $forceOverwrite);
            } catch (MenuVersionConflictException $e) {
                return $this->jsonNoStore([
                    'error' => $e->getMessage(),
                    'code' => 'version_conflict',
                    'currentVersion' => $e->currentVersion,
                ], Response::HTTP_CONFLICT);
            } catch (InvalidMenuTreeException $e) {
                return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $effectiveMenu = $discarded ?? $this->menuManager->getOrCreateMenu($code, null, $this->configuredMaxDepth, $locale);
            $liveItems = $discarded !== null ? $discarded->items : [];
            $health = $this->menuManager->inspectNodes($liveItems);
            $iconMeta = $this->buildNodeIconMeta($liveItems);

            return $this->jsonNoStore([
                'status' => 'ok',
                'hasDraft' => false,
                'name' => $effectiveMenu->name,
                'maxDepth' => min($this->configuredMaxDepth, max(1, $effectiveMenu->maxDepth)),
                'version' => $discarded !== null ? $discarded->getVersionHash() : MenuManager::UNPERSISTED_VERSION,
                'items' => $liveItems,
                'brokenIds' => $health['brokenIds'],
                'staleLabels' => (object) $health['staleLabels'],
                'iconSvgs' => (object) $iconMeta['svgs'],
                'lockedIcons' => $iconMeta['locked'],
                'availableMenus' => $this->getClampedAvailableMenus(),
            ]);
        }

        if (!array_key_exists('items', $payload) || !is_array($payload['items']) || !array_is_list($payload['items'])) {
            return $this->jsonNoStore(['error' => 'Menu items list is required.'], Response::HTTP_BAD_REQUEST);
        }

        $items = $payload['items'];
        $rawName = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        $name = $this->allowMenuManagement && $rawName !== '' ? $rawName : null;
        $asDraft = ($payload['asDraft'] ?? false) === true;

        // Enforce server-configured maxDepth ceiling (never allow client to exceed it).
        // Preserve existing menu maxDepth when management is disabled or maxDepth is omitted.
        $safeMaxDepth = null;
        if ($this->allowMenuManagement && isset($payload['maxDepth']) && is_int($payload['maxDepth'])) {
            $safeMaxDepth = min($this->configuredMaxDepth, max(1, $payload['maxDepth']));
        }

        $warmNodes = [];
        try {
            $saved = $this->menuManager->saveRawTree(
                code: $code,
                rawItems: $items,
                name: $name,
                maxDepth: $safeMaxDepth,
                locale: $locale,
                expectedVersion: $expectedVersion,
                forceOverwrite: $forceOverwrite,
                asDraft: $asDraft,
                defaultMaxDepth: $this->configuredMaxDepth,
                maxDepthCeiling: $this->configuredMaxDepth,
                denormalizedNodes: $warmNodes,
            );
        } catch (MenuVersionConflictException $e) {
            return $this->jsonNoStore([
                'error' => $e->getMessage(),
                'code' => 'version_conflict',
                'currentVersion' => $e->currentVersion,
            ], Response::HTTP_CONFLICT);
        } catch (InvalidMenuTreeException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->warmSavedMenuIcons($warmNodes);
        $health = $this->menuManager->inspectNodes($warmNodes);

        $compactMeta = $saved->metadata;
        unset($compactMeta['revisions'], $compactMeta['draft']);
        $compactMenu = [
            'code' => $saved->code,
            'name' => $saved->name,
            'maxDepth' => min($this->configuredMaxDepth, max(1, $saved->maxDepth)),
            'locale' => $saved->locale,
            'metadata' => (object) $compactMeta,
            'updatedAt' => $saved->updatedAt?->format(\DateTimeInterface::ATOM),
            'items' => $saved->items,
        ];

        return $this->jsonNoStore([
            'status' => 'ok',
            'asDraft' => $asDraft,
            'hasDraft' => isset($saved->metadata['draft']) && is_array($saved->metadata['draft']),
            'version' => $saved->getVersionHash(),
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => (object) $health['staleLabels'],
            'availableMenus' => $this->getClampedAvailableMenus(),
            'menu' => $compactMenu,
        ]);
    }

    public function cloneMenu(Request $request): JsonResponse
    {
        $guardError = $this->guardMutationRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $fromCode = isset($payload['fromCode']) && is_string($payload['fromCode']) ? trim($payload['fromCode']) : '';
        if ($fromCode === '') {
            return $this->jsonNoStore(['error' => 'Source menu code is required.'], Response::HTTP_BAD_REQUEST);
        }

        $fromLocale = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'fromLocale', $fromLocale, true, 16)) !== null) {
            return $fieldError;
        }

        try {
            $nodes = $this->menuManager->getClonedNodes($fromCode, $fromLocale);
        } catch (InvalidMenuTreeException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        $health = $this->menuManager->inspectNodes($nodes);
        $iconMeta = $this->buildNodeIconMeta($nodes);

        return $this->jsonNoStore([
            'status' => 'ok',
            'items' => $nodes,
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => (object) $health['staleLabels'],
            'iconSvgs' => (object) $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
        ]);
    }

    public function revisions(string $code, Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $rawLocale = $this->readQueryString($request, 'locale');
        $locale = $rawLocale !== '' ? $rawLocale : null;

        try {
            $revisions = $this->menuManager->getRevisions($code, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $jsonRevisions = [];
        foreach ($revisions as $revision) {
            if (isset($revision['items']) && is_array($revision['items'])) {
                $revision['items'] = self::prepareRawItemsForJson($revision['items']);
            }
            $jsonRevisions[] = $revision;
        }

        return $this->jsonNoStore([
            'code' => $code,
            'locale' => $locale,
            'revisions' => $jsonRevisions,
        ]);
    }

    /**
     * Casts associative node maps (`routeParams`, `attributes`, `extra`) to objects recursively
     * so revision JSON preserves empty or numeric-key maps as `{}` instead of `[]`.
     *
     * @param array<mixed, mixed> $items
     *
     * @return list<array<mixed, mixed>>
     */
    private static function prepareRawItemsForJson(array $items, int $depth = 1): array
    {
        if ($depth > 12) {
            return [];
        }

        $out = [];
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            foreach (['routeParams', 'attributes', 'extra'] as $mapKey) {
                if (isset($raw[$mapKey]) && is_array($raw[$mapKey])) {
                    $raw[$mapKey] = (object) $raw[$mapKey];
                }
            }
            if (isset($raw['children']) && is_array($raw['children'])) {
                $raw['children'] = self::prepareRawItemsForJson($raw['children'], $depth + 1);
            }
            $out[] = $raw;
        }

        return $out;
    }

    public function loadMenu(string $code, Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $rawLocale = $this->readQueryString($request, 'locale');
        $locale = $rawLocale !== '' ? $rawLocale : null;
        $requestedLocales = $this->parseRequestedLocales($this->readQueryString($request, 'locales'));

        try {
            $resolved = $this->menuManager->resolveEditorMenu($code, null, $this->configuredMaxDepth, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->jsonNoStore($this->buildEditorMenuPayload($resolved['menu'], $requestedLocales, $resolved['persisted']));
    }

    public function createMenu(Request $request): JsonResponse
    {
        $guardError = $this->guardMenuManagementRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $code = isset($payload['code']) && is_string($payload['code']) ? trim($payload['code']) : '';
        if ($code === '') {
            return $this->jsonNoStore(['error' => 'Menu code is required.'], Response::HTTP_BAD_REQUEST);
        }

        $rawName = isset($payload['name']) && is_string($payload['name'])
            ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $payload['name']) ?? $payload['name'])
            : '';
        if ($rawName === '') {
            return $this->jsonNoStore(['error' => 'Menu name is required.'], Response::HTTP_BAD_REQUEST);
        }

        $locale = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'locale', $locale, true, 16)) !== null) {
            return $fieldError;
        }
        $requestedDepth = isset($payload['maxDepth']) && is_int($payload['maxDepth'])
            ? $payload['maxDepth']
            : $this->configuredMaxDepth;
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        $fromCode = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'fromCode', $fromCode, true, 120)) !== null) {
            return $fieldError;
        }
        $fromLocale = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'fromLocale', $fromLocale, true, 16)) !== null) {
            return $fieldError;
        }
        $requestedLocales = $this->parseRequestedLocales($payload['locales'] ?? null);

        try {
            $created = $this->menuManager->createMenu(
                code: $code,
                name: $rawName,
                maxDepth: $safeMaxDepth,
                locale: $locale,
                fromCode: $fromCode,
                fromLocale: $fromLocale,
            );
        } catch (MenuAlreadyExistsException $e) {
            return $this->jsonNoStore([
                'error' => $e->getMessage(),
                'code' => 'menu_exists',
            ], Response::HTTP_CONFLICT);
        } catch (InvalidMenuTreeException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return $this->jsonNoStore([
            'status' => 'ok',
            ...$this->buildEditorMenuPayload($created, $requestedLocales),
        ], Response::HTTP_CREATED);
    }

    public function updateMenu(Request $request): JsonResponse
    {
        $guardError = $this->guardMenuManagementRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $code = isset($payload['code']) && is_string($payload['code']) ? trim($payload['code']) : '';
        if ($code === '') {
            return $this->jsonNoStore(['error' => 'Menu code is required.'], Response::HTTP_BAD_REQUEST);
        }

        $rawName = isset($payload['name']) && is_string($payload['name'])
            ? trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $payload['name']) ?? $payload['name'])
            : '';
        if ($rawName === '') {
            return $this->jsonNoStore(['error' => 'Menu name is required.'], Response::HTTP_BAD_REQUEST);
        }

        $locale = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'locale', $locale, true, 16)) !== null) {
            return $fieldError;
        }
        $expectedVersion = null;
        if (($fieldError = $this->readOptionalStringField($payload, 'expectedVersion', $expectedVersion, false, 64)) !== null) {
            return $fieldError;
        }
        $forceOverwrite = ($payload['forceOverwrite'] ?? false) === true;
        $safeMaxDepth = isset($payload['maxDepth']) && is_int($payload['maxDepth'])
            ? min($this->configuredMaxDepth, max(1, $payload['maxDepth']))
            : null;

        try {
            $updated = $this->menuManager->updateMenuSettings(
                code: $code,
                name: $rawName,
                maxDepth: $safeMaxDepth,
                locale: $locale,
                expectedVersion: $expectedVersion,
                forceOverwrite: $forceOverwrite,
                defaultMaxDepth: $this->configuredMaxDepth,
                maxDepthCeiling: $this->configuredMaxDepth,
            );
        } catch (MenuVersionConflictException $e) {
            return $this->jsonNoStore([
                'error' => $e->getMessage(),
                'code' => 'version_conflict',
                'currentVersion' => $e->currentVersion,
            ], Response::HTTP_CONFLICT);
        } catch (InvalidMenuTreeException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->jsonNoStore([
            'status' => 'ok',
            'code' => $updated->code,
            'name' => $updated->name,
            'locale' => $updated->locale,
            'maxDepth' => min($this->configuredMaxDepth, max(1, $updated->maxDepth)),
            'version' => $updated->getVersionHash(),
            'hasDraft' => isset($updated->metadata['draft']) && is_array($updated->metadata['draft']),
            'availableMenus' => $this->getClampedAvailableMenus(),
        ]);
    }

    public function deleteMenu(Request $request): JsonResponse
    {
        $guardError = $this->guardMenuManagementRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $code = isset($payload['code']) && is_string($payload['code']) ? trim($payload['code']) : '';
        if ($code === '') {
            return $this->jsonNoStore(['error' => 'Menu code is required.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $deletedCount = $this->menuManager->deleteMenuAllLocales($code);
        } catch (InvalidMenuTreeException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->jsonNoStore([
            'status' => 'ok',
            'deletedCode' => $code,
            'deletedCount' => $deletedCount,
            'availableMenus' => $this->getClampedAvailableMenus(),
        ]);
    }

    public function searchIcons(Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if ($this->iconProvider === null || !$this->iconProvider->isRemoteSearchAvailable()) {
            return $this->jsonNoStore([
                'available' => false,
                'allowLock' => false,
                'items' => [],
                'total' => 0,
                'sets' => [],
            ]);
        }

        $rawQuery = $this->readQueryString($request, 'q');
        $cleanQuery = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawQuery) ?? $rawQuery;
        $query = mb_substr(trim($cleanQuery), 0, self::MAX_QUERY_LENGTH, 'UTF-8');
        $rawPrefix = $this->readQueryString($request, 'prefix');
        $cleanPrefix = preg_replace('/[\x00-\x1F\x7F]+/', '', $rawPrefix) ?? $rawPrefix;
        $trimmedPrefix = mb_substr(trim($cleanPrefix), 0, 40, 'UTF-8');
        $prefix = $trimmedPrefix !== '' ? $trimmedPrefix : null;
        $limit = min(48, max(1, $this->readQueryInt($request, 'limit', 36)));

        $remote = $this->iconProvider->searchRemote($query, $prefix, $limit);

        return $this->jsonNoStore([
            'available' => true,
            'allowLock' => $this->iconProvider->isLockAllowed(),
            'items' => $remote['items'],
            'total' => $remote['total'],
            'sets' => $this->iconProvider->getRemotePrefixes(),
        ]);
    }

    public function previewIcon(Request $request): JsonResponse
    {
        $guardError = $this->guardReadRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        $rawName = $this->readQueryString($request, 'name');
        $cleanName = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawName) ?? $rawName;
        $name = mb_substr(trim($cleanName), 0, 120, 'UTF-8');
        if ($name === '') {
            return $this->jsonNoStore(['error' => 'Icon name is required.'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->iconProvider === null || !$this->iconProvider->isAvailable()) {
            return $this->jsonNoStore(['name' => $name, 'svg' => '', 'locked' => false]);
        }

        return $this->jsonNoStore([
            'name' => $name,
            'svg' => $this->iconProvider->warmAndRender($name, 18),
            'locked' => $this->iconProvider->isIconLocked($name),
        ]);
    }

    public function lockIcon(Request $request): JsonResponse
    {
        $guardError = $this->guardMutationRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if ($this->iconProvider === null || !$this->iconProvider->isLockAllowed()) {
            return $this->jsonNoStore(['error' => 'Icon locking is not available.'], Response::HTTP_BAD_REQUEST);
        }

        $payload = $this->decodeJsonPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $rawName = isset($payload['name']) && is_string($payload['name']) ? $payload['name'] : '';
        $cleanName = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawName) ?? $rawName;
        $name = mb_substr(trim($cleanName), 0, 120, 'UTF-8');
        if ($name === '') {
            return $this->jsonNoStore(['error' => 'Icon name is required.'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->iconProvider->lockIcon($name);
        if (!$result['locked']) {
            return $this->jsonNoStore(['error' => sprintf('Could not import icon "%s" from Iconify.', $name)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->jsonNoStore([
            'status' => 'ok',
            'name' => $name,
            ...$result,
        ]);
    }

    /**
     * Collects bounded pre-rendered SVGs and lock statuses for API responses.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return array{svgs: array<string, string>, locked: list<string>}
     */
    private function buildNodeIconMeta(array $nodes): array
    {
        if ($this->iconProvider === null) {
            return ['svgs' => [], 'locked' => []];
        }

        return IconNameHelper::collectBootstrapIcons($nodes, $this->iconProvider, 15);
    }

    /**
     * Pre-warms (bounded) UX Icon names referenced in the saved menu tree.
     *
     * @param list<MenuItemNode> $nodes
     */
    private function warmSavedMenuIcons(array $nodes): void
    {
        if ($this->iconProvider === null) {
            return;
        }

        IconNameHelper::warmTreeIcons($nodes, $this->iconProvider, 16);
    }

    private function guardMenuManagementRequest(Request $request): ?JsonResponse
    {
        $guardError = $this->guardMutationRequest($request);
        if ($guardError !== null) {
            return $guardError;
        }

        if (!$this->allowMenuManagement) {
            return $this->jsonNoStore(['error' => 'Menu management is disabled.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseRequestedLocales(mixed $raw): array
    {
        $candidates = [];
        if (is_string($raw) && trim($raw) !== '') {
            $candidates = explode(',', $raw, 65);
        } elseif (is_array($raw)) {
            $candidates = array_slice($raw, 0, 64);
        }

        $locales = [];
        $seen = [];
        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $trimmed = trim($candidate);
            if ($trimmed !== '' && !isset($seen[$trimmed]) && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $trimmed) === 1) {
                $seen[$trimmed] = true;
                $locales[] = $trimmed;
                if (count($locales) >= 16) {
                    break;
                }
            }
        }

        return $locales;
    }

    /**
     * @param list<string> $requestedLocales
     *
     * @return array<string, mixed>
     */
    private function buildEditorMenuPayload(MenuDefinition $menu, array $requestedLocales = [], bool $persisted = true): array
    {
        $editorItems = $this->menuManager->getDraftItems($menu) ?? $menu->items;
        $health = $this->menuManager->inspectNodes($editorItems);
        $iconMeta = $this->buildNodeIconMeta($editorItems);
        $availableMenus = $this->getClampedAvailableMenus();
        $locales = count($requestedLocales) >= 2
            ? $this->menuManager->deriveLocaleSummaries($menu->code, $requestedLocales, $availableMenus)
            : [];

        return [
            'code' => $menu->code,
            'name' => $menu->name,
            'locale' => $menu->locale,
            'maxDepth' => min($this->configuredMaxDepth, max(1, $menu->maxDepth)),
            'version' => $persisted ? $menu->getVersionHash() : MenuManager::UNPERSISTED_VERSION,
            'hasDraft' => isset($menu->metadata['draft']) && is_array($menu->metadata['draft']),
            'items' => $editorItems,
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => (object) $health['staleLabels'],
            'iconSvgs' => (object) $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
            'availableMenus' => $availableMenus,
            'locales' => $locales,
        ];
    }

    /**
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    private function getClampedAvailableMenus(): array
    {
        return array_map(
            function (array $entry): array {
                $entry['maxDepth'] = min($this->configuredMaxDepth, max(1, $entry['maxDepth']));

                return $entry;
            },
            $this->menuManager->listMenus(),
        );
    }

    /**
     * Bounds and sanitizes third-party source plugin trees by depth, total node count, field safety,
     * and divider leaf invariants before icon collection and JSON serialization.
     *
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function clampPluginNodes(array $nodes, int $maxLevels, int &$remainingBudget): array
    {
        if ($maxLevels <= 0 || $remainingBudget <= 0) {
            return [];
        }

        $clamped = [];
        foreach ($nodes as $node) {
            if ($remainingBudget <= 0) {
                break;
            }
            --$remainingBudget;
            $sanitized = $this->menuManager->sanitizePluginNode($node, true);
            $children = ($maxLevels > 1 && $remainingBudget > 0 && $sanitized->type !== 'divider' && $sanitized->children !== [])
                ? $this->clampPluginNodes($sanitized->children, $maxLevels - 1, $remainingBudget)
                : [];
            $clamped[] = $children === $sanitized->children ? $sanitized : $sanitized->withChildren($children);
        }

        return $clamped;
    }

    private function guardReadRequest(Request $request): ?JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
        if ($fetchSite === 'cross-site' || $fetchSite === 'same-site' || $this->hasCrossOriginHeader($request)) {
            return $this->jsonNoStore(['error' => 'Cross-origin read requests are not allowed.'], Response::HTTP_FORBIDDEN);
        }

        if ($this->hasInvalidUtf8Value($request->query->all())) {
            return $this->jsonNoStore(['error' => 'Invalid UTF-8 in query parameters.'], Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    private function hasInvalidUtf8Value(mixed $value, int $depth = 0): bool
    {
        if ($depth > 8) {
            return true;
        }
        if (is_string($value)) {
            return preg_match('//u', $value) !== 1;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                if ((is_string($k) && preg_match('//u', $k) !== 1) || $this->hasInvalidUtf8Value($v, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function guardMutationRequest(Request $request): ?JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
        if ($fetchSite === 'cross-site' || $fetchSite === 'same-site' || $this->hasCrossOriginHeader($request)) {
            return $this->jsonNoStore(['error' => 'Cross-site mutation requests are not allowed.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfValid($request)) {
            return $this->jsonNoStore(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
        }

        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        $mediaType = trim(explode(';', $contentType, 2)[0]);
        if ($mediaType !== 'application/json') {
            return $this->jsonNoStore(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        return null;
    }

    /**
     * @return array<mixed, mixed>|JsonResponse
     */
    private function decodeJsonPayload(Request $request): array|JsonResponse
    {
        $declaredLength = $request->headers->get('Content-Length');
        if (is_string($declaredLength) && is_numeric($declaredLength) && (int) $declaredLength > self::MAX_PAYLOAD_BYTES) {
            return $this->jsonNoStore(['error' => 'Payload exceeds maximum allowed size.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $stream = $request->getContent(true);
        $rawContent = stream_get_contents($stream, self::MAX_PAYLOAD_BYTES + 1);
        if ($rawContent === false) {
            return $this->jsonNoStore(['error' => 'Unable to read request payload.'], Response::HTTP_BAD_REQUEST);
        }
        if (\strlen($rawContent) > self::MAX_PAYLOAD_BYTES) {
            return $this->jsonNoStore(['error' => 'Payload exceeds maximum allowed size.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $payload = json_decode($rawContent, true, 32);
        if (!is_array($payload)) {
            return $this->jsonNoStore(['error' => 'Invalid or overly nested JSON payload.'], Response::HTTP_BAD_REQUEST);
        }
        if ($payload !== [] && array_is_list($payload)) {
            return $this->jsonNoStore(['error' => 'JSON payload must be an object.'], Response::HTTP_BAD_REQUEST);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse(null, $status, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
        $response->setEncodingOptions($response->getEncodingOptions() | \JSON_INVALID_UTF8_SUBSTITUTE);
        $response->setData($data);

        return $response;
    }

    private function isCsrfValid(Request $request): bool
    {
        if ($this->csrfTokenManager === null) {
            if ($this->securityChecker->isRestricted()) {
                return strtolower(trim((string) $request->headers->get('X-Requested-With', ''))) === 'xmlhttprequest';
            }

            return true;
        }

        $token = (string) $request->headers->get('X-CSRF-TOKEN', '');

        return $this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token));
    }

    private function hasCrossOriginHeader(Request $request): bool
    {
        $rawOrigin = trim((string) $request->headers->get('Origin', ''));
        if ($rawOrigin !== '') {
            if (strtolower($rawOrigin) === 'null') {
                return true;
            }
            $expectedOrigin = $this->resolveNormalizedExpectedOrigin($request);
            $actualOrigin = self::normalizeOriginUrl($rawOrigin, true);

            return $expectedOrigin === null || $actualOrigin === null || $actualOrigin !== $expectedOrigin;
        }

        $rawReferer = trim((string) $request->headers->get('Referer', ''));
        if ($rawReferer === '') {
            return false;
        }

        $expectedOrigin = $this->resolveNormalizedExpectedOrigin($request);
        $refererOrigin = self::normalizeOriginUrl($rawReferer, false);

        return $expectedOrigin === null || $refererOrigin === null || $refererOrigin !== $expectedOrigin;
    }

    private function resolveNormalizedExpectedOrigin(Request $request): ?string
    {
        try {
            return self::normalizeOriginUrl($request->getSchemeAndHttpHost(), true);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function normalizeOriginUrl(string $rawUrl, bool $strictOriginOnly): ?string
    {
        $trimmed = rtrim(trim($rawUrl), '/');
        if ($trimmed === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if ($strictOriginOnly && (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']))) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);

        return $scheme . '://' . $host . ($port !== null && !$isDefaultPort ? ':' . $port : '');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function readOptionalStringField(
        array $payload,
        string $field,
        ?string &$value,
        bool $emptyAsNull = true,
        int $maxLength = 128,
    ): ?JsonResponse {
        if (!array_key_exists($field, $payload) || $payload[$field] === null) {
            $value = null;

            return null;
        }
        if (!is_string($payload[$field]) || preg_match('//u', $payload[$field]) !== 1) {
            return $this->jsonNoStore(['error' => sprintf('Field "%s" must be a valid UTF-8 string or null.', $field)], Response::HTTP_BAD_REQUEST);
        }
        $trimmed = trim($payload[$field]);
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return $this->jsonNoStore(['error' => sprintf('Field "%s" exceeds maximum length or contains control characters.', $field)], Response::HTTP_BAD_REQUEST);
        }
        $value = ($emptyAsNull && $trimmed === '') ? null : $trimmed;

        return null;
    }

    private function isValidSourceKey(string $source): bool
    {
        return preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $source) === 1;
    }

    private function isValidEntityId(string $value): bool
    {
        return $value !== ''
            && $value !== '.'
            && $value !== '..'
            && preg_match('//u', $value) === 1
            && preg_match('/[\x00-\x1F\x7F\/\\\\]/', $value) !== 1
            && mb_strlen($value, 'UTF-8') <= 128;
    }

    private function readQueryString(Request $request, string $key): string
    {
        $all = $request->query->all();
        $value = $all[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function readQueryInt(Request $request, string $key, int $default): int
    {
        $raw = $this->readQueryString($request, $key);

        return $raw !== '' && is_numeric($raw) ? (int) $raw : $default;
    }
}
