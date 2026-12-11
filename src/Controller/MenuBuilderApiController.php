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

    public function __construct(
        private MenuManager $menuManager,
        private MenuSourceRegistry $sourceRegistry,
        private MenuSecurityChecker $securityChecker,
        private ?CsrfTokenManagerInterface $csrfTokenManager = null,
        private int $configuredMaxDepth = 4,
        private ?IconProviderInterface $iconProvider = null,
        private bool $allowMenuManagement = true,
    ) {
    }

    public function searchSource(string $source, Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $query = mb_substr($this->readQueryString($request, 'q'), 0, self::MAX_QUERY_LENGTH);
        $page = min(self::MAX_PAGE, max(1, $this->readQueryInt($request, 'page', 1)));
        $limit = min(50, max(1, $this->readQueryInt($request, 'limit', 20)));

        $result = $this->sourceRegistry->get($source)->search($query, $page, $limit);

        return $this->jsonNoStore($result->toArray());
    }

    public function resolveSubtree(string $source, string $entityId, Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $instance = $this->sourceRegistry->get($source);
        if (!$instance instanceof HierarchicalMenuSourceInterface) {
            return $this->jsonNoStore(['error' => sprintf('Source "%s" does not support hierarchical subtrees.', $source)], Response::HTTP_BAD_REQUEST);
        }

        $requestedDepth = $this->readQueryInt($request, 'maxDepth', $this->configuredMaxDepth);
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        $nodes = $instance->resolveSubtree($entityId, $safeMaxDepth);
        $iconMeta = $this->buildNodeIconMeta($nodes);

        return $this->jsonNoStore([
            'items' => array_map(static fn (MenuItemNode $node): array => $node->toArray(), $nodes),
            'iconSvgs' => $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
        ]);
    }

    public function resolveDynamic(string $source, Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->sourceRegistry->has($source)) {
            return $this->jsonNoStore(['error' => sprintf('Unknown source "%s".', $source)], Response::HTTP_NOT_FOUND);
        }

        $instance = $this->sourceRegistry->get($source);
        if (!$instance instanceof DynamicMenuSourceInterface) {
            return $this->jsonNoStore(['error' => sprintf('Source "%s" does not support dynamic children.', $source)], Response::HTTP_BAD_REQUEST);
        }

        $rawParent = $this->readQueryString($request, 'parentId');
        $parentId = $rawParent !== '' ? mb_substr($rawParent, 0, 128) : null;
        $requestedDepth = $this->readQueryInt($request, 'maxDepth', $this->configuredMaxDepth);
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        $nodes = $instance->resolveDynamicChildren($parentId, $safeMaxDepth);
        $iconMeta = $this->buildNodeIconMeta($nodes);

        return $this->jsonNoStore([
            'items' => array_map(static fn (MenuItemNode $node): array => $node->toArray(), $nodes),
            'iconSvgs' => $iconMeta['svgs'],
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

        $locale = isset($payload['locale']) && is_string($payload['locale']) && trim($payload['locale']) !== ''
            ? trim($payload['locale'])
            : null;

        $expectedVersion = isset($payload['expectedVersion']) && is_string($payload['expectedVersion'])
            ? trim($payload['expectedVersion'])
            : null;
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

            $liveItems = $discarded !== null ? $discarded->items : [];
            $health = $this->menuManager->inspectNodes($liveItems);
            $iconMeta = $this->buildNodeIconMeta($liveItems);

            return $this->jsonNoStore([
                'status' => 'ok',
                'hasDraft' => false,
                'version' => $discarded?->getVersionHash() ?? '',
                'items' => array_map(static fn (MenuItemNode $n): array => $n->toArray(), $liveItems),
                'brokenIds' => $health['brokenIds'],
                'staleLabels' => $health['staleLabels'],
                'iconSvgs' => $iconMeta['svgs'],
                'lockedIcons' => $iconMeta['locked'],
                'availableMenus' => $this->menuManager->listMenus(),
            ]);
        }

        if (!array_key_exists('items', $payload) || !is_array($payload['items']) || !array_is_list($payload['items'])) {
            return $this->jsonNoStore(['error' => 'Menu items list is required.'], Response::HTTP_BAD_REQUEST);
        }

        $items = $payload['items'];
        $rawName = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        $name = $this->allowMenuManagement && $rawName !== '' ? mb_substr($rawName, 0, 180) : null;
        $asDraft = ($payload['asDraft'] ?? false) === true;

        // Enforce server-configured maxDepth ceiling (never allow client to exceed it).
        // Preserve existing menu maxDepth when management is disabled or maxDepth is omitted.
        $safeMaxDepth = null;
        if ($this->allowMenuManagement && isset($payload['maxDepth']) && is_int($payload['maxDepth'])) {
            $safeMaxDepth = min($this->configuredMaxDepth, max(1, $payload['maxDepth']));
        }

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

        $warmNodes = $asDraft ? ($this->menuManager->getDraftItems($saved) ?? $saved->items) : $saved->items;
        $this->warmSavedMenuIcons($warmNodes);
        $health = $this->menuManager->inspectNodes($warmNodes);

        $compactMenu = $saved->toArray();
        $compactMenu['maxDepth'] = min($this->configuredMaxDepth, max(1, $saved->maxDepth));
        if (isset($compactMenu['metadata']) && is_array($compactMenu['metadata'])) {
            unset($compactMenu['metadata']['revisions'], $compactMenu['metadata']['draft']);
        }

        return $this->jsonNoStore([
            'status' => 'ok',
            'asDraft' => $asDraft,
            'hasDraft' => isset($saved->metadata['draft']) && is_array($saved->metadata['draft']),
            'version' => $saved->getVersionHash(),
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => $health['staleLabels'],
            'availableMenus' => $this->menuManager->listMenus(),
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

        $fromLocale = isset($payload['fromLocale']) && is_string($payload['fromLocale']) && trim($payload['fromLocale']) !== ''
            ? trim($payload['fromLocale'])
            : null;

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
            'items' => array_map(static fn (MenuItemNode $n): array => $n->toArray(), $nodes),
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => $health['staleLabels'],
            'iconSvgs' => $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
        ]);
    }

    public function revisions(string $code, Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $rawLocale = $this->readQueryString($request, 'locale');
        $locale = $rawLocale !== '' ? $rawLocale : null;

        try {
            $revisions = $this->menuManager->getRevisions($code, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->jsonNoStore([
            'code' => $code,
            'locale' => $locale,
            'revisions' => $revisions,
        ]);
    }

    public function loadMenu(string $code, Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $rawLocale = $this->readQueryString($request, 'locale');
        $locale = $rawLocale !== '' ? $rawLocale : null;
        $requestedLocales = $this->parseRequestedLocales($this->readQueryString($request, 'locales'));

        try {
            $menu = $this->menuManager->getOrCreateMenu($code, null, $this->configuredMaxDepth, $locale);
        } catch (InvalidMenuTreeException|\InvalidArgumentException $e) {
            return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->jsonNoStore($this->buildEditorMenuPayload($menu, $requestedLocales));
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

        $rawName = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        if ($rawName === '') {
            return $this->jsonNoStore(['error' => 'Menu name is required.'], Response::HTTP_BAD_REQUEST);
        }

        $locale = isset($payload['locale']) && is_string($payload['locale']) && trim($payload['locale']) !== ''
            ? trim($payload['locale'])
            : null;
        $requestedDepth = isset($payload['maxDepth']) && is_int($payload['maxDepth'])
            ? $payload['maxDepth']
            : $this->configuredMaxDepth;
        $safeMaxDepth = min($this->configuredMaxDepth, max(1, $requestedDepth));
        $fromCode = isset($payload['fromCode']) && is_string($payload['fromCode']) && trim($payload['fromCode']) !== ''
            ? trim($payload['fromCode'])
            : null;
        $fromLocale = isset($payload['fromLocale']) && is_string($payload['fromLocale']) && trim($payload['fromLocale']) !== ''
            ? trim($payload['fromLocale'])
            : null;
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

        $this->warmSavedMenuIcons($created->items);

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

        $rawName = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        if ($rawName === '') {
            return $this->jsonNoStore(['error' => 'Menu name is required.'], Response::HTTP_BAD_REQUEST);
        }

        $locale = isset($payload['locale']) && is_string($payload['locale']) && trim($payload['locale']) !== ''
            ? trim($payload['locale'])
            : null;
        $expectedVersion = isset($payload['expectedVersion']) && is_string($payload['expectedVersion'])
            ? trim($payload['expectedVersion'])
            : null;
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
            'availableMenus' => $this->menuManager->listMenus(),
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
            'availableMenus' => $this->menuManager->listMenus(),
        ]);
    }

    public function searchIcons(Request $request): JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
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

        $query = mb_substr($this->readQueryString($request, 'q'), 0, self::MAX_QUERY_LENGTH);
        $rawPrefix = $this->readQueryString($request, 'prefix');
        $prefix = $rawPrefix !== '' ? $rawPrefix : null;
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
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $name = mb_substr($this->readQueryString($request, 'name'), 0, 120);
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

        $name = isset($payload['name']) && is_string($payload['name']) ? mb_substr(trim($payload['name']), 0, 120) : '';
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
            $candidates = explode(',', $raw);
        } elseif (is_array($raw)) {
            $candidates = $raw;
        }

        $locales = [];
        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $trimmed = trim($candidate);
            if ($trimmed !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $trimmed) === 1) {
                $locales[] = $trimmed;
            }
        }

        return array_slice(array_values(array_unique($locales)), 0, 16);
    }

    /**
     * @param list<string> $requestedLocales
     *
     * @return array<string, mixed>
     */
    private function buildEditorMenuPayload(MenuDefinition $menu, array $requestedLocales = []): array
    {
        $editorItems = $this->menuManager->getDraftItems($menu) ?? $menu->items;
        $health = $this->menuManager->inspectNodes($editorItems);
        $iconMeta = $this->buildNodeIconMeta($editorItems);
        $locales = count($requestedLocales) >= 2
            ? $this->menuManager->getLocaleSummaries($menu->code, $requestedLocales)
            : [];

        return [
            'code' => $menu->code,
            'name' => $menu->name,
            'locale' => $menu->locale,
            'maxDepth' => min($this->configuredMaxDepth, max(1, $menu->maxDepth)),
            'version' => $menu->getVersionHash(),
            'hasDraft' => isset($menu->metadata['draft']) && is_array($menu->metadata['draft']),
            'items' => array_map(static fn (MenuItemNode $n): array => $n->toArray(), $editorItems),
            'brokenIds' => $health['brokenIds'],
            'staleLabels' => $health['staleLabels'],
            'iconSvgs' => $iconMeta['svgs'],
            'lockedIcons' => $iconMeta['locked'],
            'availableMenus' => $this->menuManager->listMenus(),
            'locales' => $locales,
        ];
    }

    private function guardMutationRequest(Request $request): ?JsonResponse
    {
        if (!$this->securityChecker->canEdit()) {
            return $this->jsonNoStore(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $fetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
        if ($fetchSite === 'cross-site') {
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

        $rawContent = $request->getContent();
        if (strlen($rawContent) > self::MAX_PAYLOAD_BYTES) {
            return $this->jsonNoStore(['error' => 'Payload exceeds maximum allowed size.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $payload = json_decode($rawContent, true, 32);
        if (!is_array($payload)) {
            return $this->jsonNoStore(['error' => 'Invalid or overly nested JSON payload.'], Response::HTTP_BAD_REQUEST);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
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
