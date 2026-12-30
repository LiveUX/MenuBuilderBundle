<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Twig\Components;

use LiveUX\MenuBuilderBundle\Bridge\FileManager\FileManagerBridge;
use LiveUX\MenuBuilderBundle\Bridge\UxIcons\IconNameHelper;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Controller\MenuBuilderApiController;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Source\MenuSourceRegistry;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

#[AsTwigComponent('LiveUX:MenuBuilder', template: '@LiveUXMenuBuilder/components/menu_builder.html.twig')]
final class MenuBuilderComponent
{
    private const int MAX_INITIAL_JSON_BYTES = 524288; // 512 KB

    public string $code = 'main';
    public ?string $name = null;
    public ?string $locale = null;
    /** @var list<string>|null */
    public ?array $locales = null;
    public ?int $maxDepth = null;
    public ?string $skin = null;
    public ?string $inputName = null;
    public ?string $inputId = null;
    /** @var array<int|string, mixed> */
    public array $inputAttr = [];
    public ?string $initialJson = null;
    public bool $disabled = false;
    public ?bool $allowMenuManagement = null;
    public ?string $editorUrlTemplate = null;
    public ?string $fileManagerProfile = null;

    private ?string $instanceId = null;

    /** @var array{key: string, profile: ?string}|null */
    private ?array $fileManagerProfileCache = null;

    /** @var list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>|null */
    private ?array $menuListCache = null;

    /** @var \WeakMap<MenuDefinition, list<MenuItemNode>> */
    private \WeakMap $editorItemsCache;

    /** @var \WeakMap<MenuDefinition, array{brokenIds: list<string>, staleLabels: array<string, array{current: string, fresh: string}>}> */
    private \WeakMap $healthCache;

    /** @var \WeakMap<MenuDefinition, array{svgs: array<string, string>, locked: list<string>}> */
    private \WeakMap $iconBootstrapCache;

    /** @var \WeakMap<MenuDefinition, bool> */
    private \WeakMap $persistedMenus;

    /**
     * @param array<string, array<string, mixed>> $extraFields
     * @param list<string>                        $customIcons
     * @param list<string>                        $configuredLocales
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly MenuSourceRegistry $sourceRegistry,
        private readonly TreeSerializer $serializer,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
        private readonly string $defaultSkin = 'modern',
        private readonly int $defaultMaxDepth = 4,
        private readonly array $extraFields = [],
        private readonly array $customIcons = [],
        private readonly ?IconProviderInterface $iconProvider = null,
        private readonly array $configuredLocales = [],
        private readonly ?MenuSecurityChecker $securityChecker = null,
        private readonly bool $defaultAllowMenuManagement = true,
        private readonly ?FileManagerBridge $fileManagerBridge = null,
    ) {
        $this->editorItemsCache = new \WeakMap();
        $this->healthCache = new \WeakMap();
        $this->iconBootstrapCache = new \WeakMap();
        $this->persistedMenus = new \WeakMap();
    }

    public function hasEditPermission(): bool
    {
        return $this->securityChecker === null || $this->securityChecker->canEdit();
    }

    public function canEdit(): bool
    {
        if ($this->disabled) {
            return false;
        }

        return $this->hasEditPermission();
    }

    public function isFormMode(): bool
    {
        return $this->inputName !== null || $this->initialJson !== null;
    }

    public function getInstanceId(): string
    {
        if ($this->instanceId === null) {
            if ($this->inputId !== null && trim($this->inputId) !== '') {
                $safeInputId = substr(preg_replace('/[^a-zA-Z0-9_-]/', '_', trim($this->inputId)) ?? 'menu', 0, 128);
                $this->instanceId = $safeInputId !== '' ? $safeInputId : 'menu';
            } else {
                $this->instanceId = $this->resolveSafeCode() . '-' . bin2hex(random_bytes(4));
            }
        }

        return $this->instanceId;
    }

    public function getEffectiveSkin(): string
    {
        $candidate = $this->skin !== null && trim($this->skin) !== '' ? trim($this->skin) : trim($this->defaultSkin);
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $candidate) === 1) {
            return $candidate;
        }
        $fallback = trim($this->defaultSkin);

        return preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $fallback) === 1 ? $fallback : 'modern';
    }

    public function getEffectiveMaxDepth(?MenuDefinition $menu = null): int
    {
        $ceiling = $this->isFormMode() ? 10 : min(10, max(1, $this->defaultMaxDepth));
        if ($this->maxDepth !== null) {
            return min($ceiling, max(1, $this->maxDepth));
        }

        if (!$this->isFormMode() && $menu !== null) {
            return min($ceiling, max(1, $menu->maxDepth));
        }

        return min($ceiling, max(1, $this->defaultMaxDepth));
    }

    public function getMenu(): MenuDefinition
    {
        $safeCode = $this->resolveSafeCode();
        $effectiveLocale = $this->resolveInitialLocale();

        if ($this->isFormMode()) {
            $items = [];
            if ($this->initialJson !== null && trim($this->initialJson) !== '' && \strlen($this->initialJson) <= self::MAX_INITIAL_JSON_BYTES) {
                $decoded = json_decode($this->initialJson, true, 32);
                if (is_array($decoded) && array_is_list($decoded)) {
                    try {
                        $items = $this->serializer->denormalizeItems($decoded);
                    } catch (InvalidMenuTreeException) {
                        $items = [];
                    }
                }
            }

            $formMenu = new MenuDefinition(
                code: $safeCode,
                name: $this->name ?? ucfirst(str_replace(['-', '_'], ' ', $safeCode)),
                items: $items,
                maxDepth: $this->getEffectiveMaxDepth(),
                locale: $effectiveLocale,
            );
            $this->persistedMenus[$formMenu] = false;

            return $formMenu;
        }

        $resolved = $this->menuManager->resolveEditorMenu($safeCode, $this->name, $this->getEffectiveMaxDepth(), $effectiveLocale);
        $this->persistedMenus[$resolved['menu']] = $resolved['persisted'];

        return $resolved['menu'];
    }

    public function getEditorVersion(MenuDefinition $menu): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        $isPersisted = $this->persistedMenus[$menu] ?? ($menu->updatedAt !== null || $menu->items !== [] || $menu->metadata !== []);

        return $isPersisted ? $menu->getVersionHash() : MenuManager::UNPERSISTED_VERSION;
    }

    /**
     * Returns draft items if a server draft exists (in standalone mode), otherwise live items (memoized per render).
     *
     * @return list<MenuItemNode>
     */
    public function getEditorItems(MenuDefinition $menu): array
    {
        if (isset($this->editorItemsCache[$menu])) {
            return $this->editorItemsCache[$menu];
        }

        if ($this->isFormMode()) {
            return $this->editorItemsCache[$menu] = $menu->items;
        }

        return $this->editorItemsCache[$menu] = ($this->menuManager->getDraftItems($menu) ?? $menu->items);
    }

    /**
     * Bounded, UTF-8-safe normalized JSON value for disabled form-mode `<input type="hidden" disabled>`.
     */
    public function getDisabledInputValue(): string
    {
        $items = $this->getEditorItems($this->getMenu());

        return json_encode(
            $items,
            \JSON_UNESCAPED_UNICODE | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR,
        );
    }

    public function hasDraft(MenuDefinition $menu): bool
    {
        if ($this->isFormMode()) {
            return false;
        }

        return isset($menu->metadata['draft']) && is_array($menu->metadata['draft']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getSources(): array
    {
        return $this->sourceRegistry->describeAll();
    }

    /**
     * @return list<string>
     */
    public function getBrokenNodeIds(MenuDefinition $menu): array
    {
        return $this->inspectMenuHealth($menu)['brokenIds'];
    }

    /**
     * @return array<string, array{current: string, fresh: string}>
     */
    public function getStaleLabels(MenuDefinition $menu): array
    {
        return $this->inspectMenuHealth($menu)['staleLabels'];
    }

    /**
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function getAvailableMenus(?MenuDefinition $currentMenu = null): array
    {
        if ($this->isFormMode() || !$this->canEdit()) {
            return [];
        }

        $ceiling = $this->getConfiguredMaxDepthCeiling();
        $menus = array_map(
            static function (array $entry) use ($ceiling): array {
                $entry['maxDepth'] = min($ceiling, max(1, $entry['maxDepth']));

                return $entry;
            },
            $this->getCachedMenuList(),
        );
        if ($currentMenu !== null) {
            $foundCurrent = false;
            foreach ($menus as $entry) {
                if ($entry['code'] === $currentMenu->code && ($entry['locale'] ?? null) === $currentMenu->locale) {
                    $foundCurrent = true;
                    break;
                }
            }

            if (!$foundCurrent) {
                $menus[] = [
                    'code' => $currentMenu->code,
                    'name' => $currentMenu->name,
                    'locale' => $currentMenu->locale,
                    'maxDepth' => min($ceiling, max(1, $currentMenu->maxDepth)),
                    'itemCount' => $this->menuManager->countTreeNodes($this->getEditorItems($currentMenu)),
                    'hasDraft' => $this->hasDraft($currentMenu),
                ];
            }
        }

        return $menus;
    }

    public function isMenuManagementEnabled(): bool
    {
        if ($this->isFormMode() || !$this->canEdit() || $this->getLoadUrlTemplate() === '') {
            return false;
        }

        return $this->allowMenuManagement ?? $this->defaultAllowMenuManagement;
    }

    public function getConfiguredMaxDepthCeiling(): int
    {
        return $this->isFormMode() ? 10 : min(10, max(1, $this->defaultMaxDepth));
    }

    public function getEffectiveEditorUrlTemplate(): string
    {
        return $this->editorUrlTemplate !== null ? trim($this->editorUrlTemplate) : '';
    }

    public function getRevisionsUrlTemplate(): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_revisions', ['code' => '__CODE__']);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getCreateMenuUrl(): string
    {
        if (!$this->isMenuManagementEnabled()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_create');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getUpdateMenuUrl(): string
    {
        if (!$this->isMenuManagementEnabled()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_update');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getDeleteMenuUrl(): string
    {
        if (!$this->isMenuManagementEnabled()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_delete');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getExtraFields(): array
    {
        return $this->extraFields;
    }

    /**
     * @return list<string>
     */
    public function getCustomIcons(): array
    {
        return $this->customIcons;
    }

    public function getRevisionsUrl(MenuDefinition $menu): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        try {
            $params = ['code' => $menu->code];
            if ($menu->locale !== null && $menu->locale !== '') {
                $params['locale'] = $menu->locale;
            }

            return $this->urlGenerator->generate('liveux_menu_builder_revisions', $params);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getSaveUrl(): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_save');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getCloneUrl(): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_clone');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getSourceUrlTemplate(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_source_search', ['source' => '__SOURCE__']);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getSubtreeUrlTemplate(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_source_subtree', [
                'source' => '__SOURCE__',
                'entityId' => '__ID__',
            ]);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getDynamicUrlTemplate(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_source_dynamic', [
                'source' => '__SOURCE__',
            ]);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getCsrfToken(): string
    {
        if ($this->csrfTokenManager === null || !$this->canEdit()) {
            return '';
        }

        return $this->csrfTokenManager->getToken(MenuBuilderApiController::CSRF_TOKEN_ID)->getValue();
    }

    public function isUxIconsEnabled(): bool
    {
        return $this->iconProvider !== null && $this->iconProvider->isAvailable();
    }

    public function isIconifySearchEnabled(): bool
    {
        return $this->iconProvider !== null && $this->iconProvider->isRemoteSearchAvailable();
    }

    public function isIconLockAllowed(): bool
    {
        return $this->iconProvider !== null && $this->iconProvider->isLockAllowed();
    }

    /**
     * @return list<string>
     */
    public function getIconifyPrefixes(): array
    {
        return $this->iconProvider !== null ? $this->iconProvider->getRemotePrefixes() : [];
    }

    public function getIconsSearchUrl(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_icons_search');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getIconPreviewUrl(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_icons_preview');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getIconLockUrl(): string
    {
        try {
            return $this->urlGenerator->generate('liveux_menu_builder_icons_lock');
        } catch (\Throwable) {
            return '';
        }
    }

    public function getLoadUrlTemplate(): string
    {
        if ($this->isFormMode()) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_menu_builder_load', ['code' => '__CODE__']);
        } catch (\Throwable) {
            return '';
        }
    }

    public function isExpressionLanguageEnabled(): bool
    {
        return $this->securityChecker !== null && $this->securityChecker->isExpressionLanguageAvailable();
    }

    public function isFileManagerEnabled(): bool
    {
        return $this->resolveAuthorizedFileManagerProfile() !== null;
    }

    public function getEffectiveFileManagerProfile(): string
    {
        if (!$this->canEdit() || $this->fileManagerBridge === null) {
            return '';
        }

        return $this->resolveAuthorizedFileManagerProfile() ?? '';
    }

    public function getFileManagerDialogUrl(): string
    {
        if (!$this->isFileManagerEnabled() || $this->fileManagerBridge === null) {
            return '';
        }

        return $this->fileManagerBridge->getDialogUrl();
    }

    private function resolveAuthorizedFileManagerProfile(): ?string
    {
        if (!$this->canEdit() || $this->fileManagerBridge === null) {
            return null;
        }

        $cacheKey = $this->fileManagerProfile ?? '';
        if ($this->fileManagerProfileCache !== null && $this->fileManagerProfileCache['key'] === $cacheKey) {
            return $this->fileManagerProfileCache['profile'];
        }

        $resolved = $this->fileManagerBridge->resolveAuthorizedProfile($this->fileManagerProfile);
        $this->fileManagerProfileCache = ['key' => $cacheKey, 'profile' => $resolved];

        return $resolved;
    }

    /**
     * @return list<string>
     */
    public function getEffectiveLocales(): array
    {
        if ($this->isFormMode()) {
            return [];
        }

        $source = $this->locales !== null ? $this->locales : $this->configuredLocales;
        $list = [];
        foreach ($source as $loc) {
            $trimmed = trim($loc);
            if ($trimmed !== '' && self::isValidLocaleToken($trimmed)) {
                $list[] = $trimmed;
            }
        }
        $explicitLocale = $this->locale !== null ? trim($this->locale) : '';
        if ($list !== [] && $explicitLocale !== '' && self::isValidLocaleToken($explicitLocale) && !in_array($explicitLocale, $list, true)) {
            array_unshift($list, $explicitLocale);
        }

        return array_values(array_unique($list));
    }

    /**
     * @return list<array{locale: string, itemCount: int, hasDraft: bool}>
     */
    public function getLocaleSummaries(MenuDefinition $menu): array
    {
        if ($this->isFormMode() || !$this->canEdit() || $this->getLoadUrlTemplate() === '') {
            return [];
        }

        $locales = $this->getEffectiveLocales();
        if (count($locales) < 2) {
            return [];
        }

        return $this->menuManager->deriveLocaleSummaries($menu->code, $locales, $this->getCachedMenuList());
    }

    /**
     * Returns allowlisted safe HTML attributes (e.g. `data-model`, `data-*`, `aria-*`) forwarded from Symfony Form `attr`.
     *
     * @return array<string, string>
     */
    public function getSafeInputAttributes(): array
    {
        $safe = [];
        foreach ($this->inputAttr as $rawName => $rawVal) {
            if (count($safe) >= 32) {
                break;
            }
            if (
                !is_string($rawName)
                || (!is_string($rawVal) && !is_int($rawVal) && !(is_float($rawVal) && is_finite($rawVal)) && !is_bool($rawVal))
            ) {
                continue;
            }
            $name = strtolower(trim($rawName));
            if (
                $name === 'data-controller'
                || $name === 'data-action'
                || str_starts_with($name, 'data-liveux--menu-builder-')
            ) {
                continue;
            }
            if (preg_match('/^(?:data-|aria-)[a-z0-9\-]{1,58}\z/', $name) !== 1) {
                continue;
            }
            if (is_bool($rawVal)) {
                if ($rawVal) {
                    $safe[$name] = $name;
                }
                continue;
            }
            $strVal = (string) $rawVal;
            if (
                preg_match('//u', $strVal) !== 1
                || mb_strlen($strVal, 'UTF-8') > 512
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $strVal) === 1
            ) {
                continue;
            }
            $safe[$name] = $strVal;
        }

        return $safe;
    }

    /**
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    private function getCachedMenuList(): array
    {
        if ($this->menuListCache === null) {
            $this->menuListCache = $this->menuManager->listMenus();
        }

        return $this->menuListCache;
    }

    /**
     * Returns names of icons already present in this menu that are locked locally on disk.
     *
     * @return list<string>
     */
    public function getInitialLockedIcons(MenuDefinition $menu): array
    {
        return $this->getIconBootstrap($menu)['locked'];
    }

    /**
     * Pre-renders SVGs for icons already assigned to items in this menu (zero initial AJAX requests, bounded).
     *
     * @return array<string, string>
     */
    public function getInitialIconSvgs(MenuDefinition $menu): array
    {
        return $this->getIconBootstrap($menu)['svgs'];
    }

    private function resolveSafeCode(): string
    {
        $trimmed = trim($this->code);
        if (
            preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $trimmed) === 1
            && preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])\z/i', $trimmed) !== 1
        ) {
            return $trimmed;
        }

        return 'main';
    }

    private static function isValidLocaleToken(string $locale): bool
    {
        return preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $locale) === 1;
    }

    private function resolveInitialLocale(): ?string
    {
        if ($this->locale !== null && trim($this->locale) !== '') {
            $trimmed = trim($this->locale);
            if (self::isValidLocaleToken($trimmed)) {
                return $trimmed;
            }
        }

        if (!$this->isFormMode()) {
            $locales = $this->getEffectiveLocales();
            if ($locales !== []) {
                return $locales[0];
            }
        }

        return null;
    }

    /**
     * @return array{brokenIds: list<string>, staleLabels: array<string, array{current: string, fresh: string}>}
     */
    private function inspectMenuHealth(MenuDefinition $menu): array
    {
        if (isset($this->healthCache[$menu])) {
            return $this->healthCache[$menu];
        }

        return $this->healthCache[$menu] = $this->menuManager->inspectNodes($this->getEditorItems($menu));
    }

    /**
     * @return array{svgs: array<string, string>, locked: list<string>}
     */
    private function getIconBootstrap(MenuDefinition $menu): array
    {
        if (isset($this->iconBootstrapCache[$menu])) {
            return $this->iconBootstrapCache[$menu];
        }

        if ($this->iconProvider === null) {
            return $this->iconBootstrapCache[$menu] = ['svgs' => [], 'locked' => []];
        }

        return $this->iconBootstrapCache[$menu] = IconNameHelper::collectBootstrapIcons(
            $this->getEditorItems($menu),
            $this->iconProvider,
            15,
        );
    }
}
