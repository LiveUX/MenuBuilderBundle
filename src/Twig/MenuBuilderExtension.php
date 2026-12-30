<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Twig;

use LiveUX\MenuBuilderBundle\Bridge\UxIcons\IconNameHelper;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class MenuBuilderExtension extends AbstractExtension implements ResetInterface
{
    private const array PRESET_TEMPLATES = [
        'navbar' => '@LiveUXMenuBuilder/render/navbar.html.twig',
        'mega' => '@LiveUXMenuBuilder/render/mega.html.twig',
        'footer' => '@LiveUXMenuBuilder/render/footer.html.twig',
        'mobile_accordion' => '@LiveUXMenuBuilder/render/mobile_accordion.html.twig',
        'sitemap' => '@LiveUXMenuBuilder/render/sitemap.html.twig',
    ];

    /** @var array<string, list<MenuItemNode>> */
    private array $requestMenuCache = [];

    /** @var \WeakMap<MenuItemNode, array{0?: bool, 1?: bool}> */
    private \WeakMap $activeCheckCache;

    private ?Request $activeCacheRequest = null;

    /**
     * @var array{
     *     requestUri: string,
     *     pathInfo: string,
     *     normPath: string,
     *     decodedPath: string,
     *     host: string,
     *     scheme: string,
     *     port: int,
     *     baseCandidates: list<array{raw: string, decoded: string}>,
     *     queryParams: array<string, mixed>,
     * }|null
     */
    private ?array $activeRequestSnapshot = null;

    /** @var array<string, string> */
    private readonly array $presetTemplates;

    /** @var array<string, true> */
    private readonly array $allowedTemplateSet;

    /**
     * @param array<string, string> $customTemplates
     * @param list<string>          $allowedTemplates
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly RequestStack $requestStack,
        private readonly ?IconProviderInterface $iconProvider = null,
        array $customTemplates = [],
        array $allowedTemplates = [],
    ) {
        $this->activeCheckCache = new \WeakMap();

        $presets = self::PRESET_TEMPLATES;
        $allowlist = [];
        foreach (self::PRESET_TEMPLATES as $builtInTemplate) {
            $allowlist[$builtInTemplate] = true;
        }
        foreach ($customTemplates as $rawPreset => $rawTemplate) {
            $presetKey = trim((string) $rawPreset);
            $safeTemplate = self::sanitizeConfiguredTemplateName($rawTemplate);
            if ($safeTemplate !== null && preg_match('/^[a-zA-Z0-9_-]{1,64}\z/', $presetKey) === 1) {
                $presets[$presetKey] = $safeTemplate;
                $allowlist[$safeTemplate] = true;
            }
        }
        foreach ($allowedTemplates as $rawAllowed) {
            $safeAllowed = self::sanitizeConfiguredTemplateName($rawAllowed);
            if ($safeAllowed !== null) {
                $allowlist[$safeAllowed] = true;
            }
        }

        $this->presetTemplates = $presets;
        $this->allowedTemplateSet = $allowlist;
    }

    public function reset(): void
    {
        $this->requestMenuCache = [];
        $this->activeCheckCache = new \WeakMap();
        $this->activeCacheRequest = null;
        $this->activeRequestSnapshot = null;
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('liveux_menu_items', [$this, 'getMenuItems']),
            new TwigFunction('liveux_menu', [$this, 'renderMenu'], ['needs_environment' => true, 'is_safe' => ['html']]),
            new TwigFunction('liveux_menu_is_active', [$this, 'isNodeActive']),
            new TwigFunction('liveux_menu_breadcrumb', [$this, 'getBreadcrumb']),
            new TwigFunction('liveux_menu_breadcrumb_jsonld', [$this, 'renderBreadcrumbJsonLd'], ['is_safe' => ['html']]),
            new TwigFunction('liveux_menu_etag', [$this, 'getMenuEtag']),
            new TwigFunction('liveux_menu_icon', [$this, 'renderIcon'], ['is_safe' => ['html']]),
            new TwigFunction('liveux_menu_badge_style', [$this, 'getBadgeStyle']),
            new TwigFunction('liveux_menu_is_safe_url', [$this, 'isSafeMenuUrl']),
        ];
    }

    public function isSafeMenuUrl(?string $url, bool $allowMailtoTel = true, bool $allowFragmentOnly = true): bool
    {
        if ($url === null) {
            return false;
        }
        $trimmed = trim($url);

        return $trimmed !== '' && TreeValidator::isSafeUrl($url, $allowMailtoTel, $allowFragmentOnly);
    }

    public function getBadgeStyle(MenuItemNode $item): string
    {
        if (
            $item->badgeVariant !== 'custom'
            || $item->badgeColor === null
            || preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', $item->badgeColor) !== 1
        ) {
            return '';
        }

        return sprintf('background:%s;color:%s;', $item->badgeColor, self::getContrastTextColor($item->badgeColor));
    }

    public static function getContrastTextColor(string $hexColor): string
    {
        $clean = ltrim($hexColor, '#');
        $len = strlen($clean);
        $a = 1.0;
        if ($len === 3 || $len === 4) {
            $r = (int) hexdec($clean[0] . $clean[0]);
            $g = (int) hexdec($clean[1] . $clean[1]);
            $b = (int) hexdec($clean[2] . $clean[2]);
            if ($len === 4) {
                $a = ((float) hexdec($clean[3] . $clean[3])) / 255.0;
            }
        } elseif ($len === 6 || $len === 8) {
            $r = (int) hexdec(substr($clean, 0, 2));
            $g = (int) hexdec(substr($clean, 2, 2));
            $b = (int) hexdec(substr($clean, 4, 2));
            if ($len === 8) {
                $a = ((float) hexdec(substr($clean, 6, 2))) / 255.0;
            }
        } else {
            return '#ffffff';
        }

        if ($a < 1.0) {
            $r = (int) round(($r * $a) + (255.0 * (1.0 - $a)));
            $g = (int) round(($g * $a) + (255.0 * (1.0 - $a)));
            $b = (int) round(($b * $a) + (255.0 * (1.0 - $a)));
        }

        $lum = (0.2126 * self::linearizeChannel($r))
            + (0.7152 * self::linearizeChannel($g))
            + (0.0722 * self::linearizeChannel($b));

        return $lum > 0.1791 ? '#000000' : '#ffffff';
    }

    /**
     * Renders a menu item's icon via optional symfony/ux-icons bridge, falling back to safe CSS icon classes.
     *
     * @param array<mixed, mixed> $attributes
     */
    public function renderIcon(?string $icon, array $attributes = []): string
    {
        if ($icon === null) {
            return '';
        }

        $trimmed = trim($icon);
        if ($trimmed === '') {
            return '';
        }

        $safeAttrs = $this->filterSafeIconAttributes($attributes);
        $isCssClassIcon = IconNameHelper::isCssClassIcon($trimmed);

        if (!$isCssClassIcon && $this->iconProvider !== null && $this->iconProvider->isAvailable()) {
            $merged = [
                'class' => 'lmb-nav-icon-svg',
                'width' => '16',
                'height' => '16',
                'aria-hidden' => 'true',
                ...$safeAttrs,
            ];
            $svg = $this->iconProvider->render($trimmed, $merged);
            if ($svg !== '') {
                return $svg;
            }
        }

        // Graceful fallback for CSS icon classes (e.g. "fa-solid fa-home", "bi bi-house").
        if ($isCssClassIcon && preg_match('/^[a-zA-Z0-9 _-]{2,100}\z/', $trimmed) === 1) {
            $class = $trimmed;
            if (isset($safeAttrs['class']) && is_string($safeAttrs['class']) && trim($safeAttrs['class']) !== '') {
                $class .= ' ' . trim($safeAttrs['class']);
            }
            $ariaHiddenAttr = ' aria-hidden="true"';
            if (array_key_exists('aria-hidden', $safeAttrs)) {
                $ah = $safeAttrs['aria-hidden'];
                if ($ah === false || $ah === 'false' || $ah === '') {
                    $ariaHiddenAttr = '';
                } elseif (is_string($ah)) {
                    $ariaHiddenAttr = sprintf(' aria-hidden="%s"', htmlspecialchars($ah, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'));
                }
            }
            $extraHtml = '';
            foreach ($safeAttrs as $attrKey => $attrVal) {
                if ($attrKey === 'class' || $attrKey === 'aria-hidden') {
                    continue;
                }
                if ($attrVal === true) {
                    $extraHtml .= ' ' . $attrKey;
                } elseif (is_string($attrVal)) {
                    $extraHtml .= sprintf(' %s="%s"', $attrKey, htmlspecialchars($attrVal, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'));
                }
            }

            return sprintf(
                '<i class="%s"%s%s></i>',
                htmlspecialchars($class, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
                $ariaHiddenAttr,
                $extraHtml,
            );
        }

        return '';
    }

    public function getMenuEtag(string $code, ?string $locale = null, bool $varyBySecurity = true): string
    {
        $resolvedLocale = $this->resolveEffectiveLocale($locale, $this->requestStack->getCurrentRequest());

        return $this->menuManager->getMenuEtag($code, $resolvedLocale, $varyBySecurity);
    }

    /**
     * @return list<MenuItemNode>
     */
    public function getMenuItems(string $code, ?string $locale = null, bool $fallbackToRequestLocale = true): array
    {
        $request = $this->requestStack->getCurrentRequest();
        $resolvedLocale = $this->resolveEffectiveLocale($locale, $fallbackToRequestLocale ? $request : null);

        // Never memoize across CLI / Messenger worker invocations where Request is null.
        if ($request === null) {
            return $this->menuManager->getRenderableItems($code, $resolvedLocale);
        }

        $this->syncActiveRequest($request);
        if (
            $this->activeRequestSnapshot !== null
            && (
                $this->activeRequestSnapshot['requestUri'] !== $request->getRequestUri()
                || $this->activeRequestSnapshot['pathInfo'] !== $request->getPathInfo()
                || $this->activeRequestSnapshot['queryParams'] !== $request->query->all()
            )
        ) {
            $this->requestMenuCache = [];
            $this->activeCheckCache = new \WeakMap();
            $this->activeRequestSnapshot = null;
        }

        $cacheKey = $code
            . "\0" . ($resolvedLocale ?? '*')
            . "\0" . $request->getLocale()
            . "\0" . $this->resolveSafeRequestHost($request)
            . "\0" . $request->getRequestUri()
            . "\0" . $request->getPathInfo()
            . "\0" . $this->menuManager->getRuntimeVersion()
            . "\0" . $this->menuManager->getSecurityCacheContextKey()
            . "\0" . $this->menuManager->getUrlCacheContextKey();
        if (array_key_exists($cacheKey, $this->requestMenuCache)) {
            return $this->requestMenuCache[$cacheKey];
        }

        return $this->requestMenuCache[$cacheKey] = $this->menuManager->getRenderableItems($code, $resolvedLocale);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function renderMenu(Environment $twig, string $code, array $options = []): string
    {
        $hasExplicitLocale = array_key_exists('locale', $options);
        $rawLocale = $hasExplicitLocale && is_string($options['locale']) ? trim($options['locale']) : null;
        $locale = $rawLocale !== null && $rawLocale !== '' ? $rawLocale : null;
        $fallbackToRequestLocale = !$hasExplicitLocale;

        $preset = isset($options['preset']) && is_string($options['preset']) ? $options['preset'] : 'navbar';
        if (isset($options['template']) && is_string($options['template']) && trim($options['template']) !== '') {
            $candidateTemplate = trim($options['template']);
            if (!isset($this->allowedTemplateSet[$candidateTemplate])) {
                throw new \InvalidArgumentException(sprintf('Template "%s" is not allowlisted for liveux_menu(). Register it under "liveux_menu_builder.templates" or "liveux_menu_builder.allowed_templates".', self::formatSafeTemplateErrorName($candidateTemplate)));
            }
            $template = $candidateTemplate;
        } else {
            $template = $this->presetTemplates[$preset] ?? self::PRESET_TEMPLATES['navbar'];
        }

        $items = $this->getMenuItems($code, $locale, $fallbackToRequestLocale);

        return $twig->render($template, [
            'code' => $code,
            'items' => $items,
            'options' => $options,
        ]);
    }

    private static function sanitizeConfiguredTemplateName(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if (
            $trimmed === ''
            || mb_strlen($trimmed, 'UTF-8') > 180
            || !str_ends_with(strtolower($trimmed), '.twig')
            || str_contains($trimmed, '..')
            || str_contains($trimmed, '\\')
            || preg_match('//u', $trimmed) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
        ) {
            return null;
        }

        return $trimmed;
    }

    private static function formatSafeTemplateErrorName(string $raw): string
    {
        $utf8 = preg_match('//u', $raw) === 1 ? $raw : mb_scrub($raw, 'UTF-8');
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8) ?? $utf8;

        return mb_strlen($clean, 'UTF-8') > 80 ? mb_substr($clean, 0, 80, 'UTF-8') . '...' : $clean;
    }

    /**
     * Returns the active ancestor-to-leaf breadcrumb trail for the current request.
     *
     * @return list<MenuItemNode>
     */
    public function getBreadcrumb(string $code, ?string $locale = null): array
    {
        $items = $this->getMenuItems($code, $locale);
        $trail = [];
        $this->findActiveTrail($items, $trail);

        return $trail;
    }

    /**
     * Renders a Schema.org BreadcrumbList JSON-LD script tag for the active menu trail.
     */
    public function renderBreadcrumbJsonLd(string $code, ?string $locale = null): string
    {
        $trail = $this->getBreadcrumb($code, $locale);
        if ($trail === []) {
            return '';
        }

        $request = $this->requestStack->getCurrentRequest();
        $origin = '';
        if ($request !== null) {
            try {
                if ($request->getHost() !== '') {
                    $origin = $request->getSchemeAndHttpHost();
                }
            } catch (SuspiciousOperationException) {
                $origin = '';
            }
        }
        $nonDividerTrail = [];
        foreach ($trail as $node) {
            if ($node->type !== 'divider') {
                $nonDividerTrail[] = $node;
            }
        }
        if ($nonDividerTrail === []) {
            return '';
        }

        $lastIndex = count($nonDividerTrail) - 1;
        $itemList = [];
        $position = 0;

        foreach ($nonDividerTrail as $index => $node) {
            $url = trim($node->url);
            $isQueryOnly = str_starts_with($url, '?') && strlen($url) > 1 && !str_starts_with($url, '?#');
            $hasNavigableUrl = $url !== ''
                && mb_strlen($url, 'UTF-8') <= TreeValidator::MAX_URL_LENGTH
                && (
                    $isQueryOnly
                        ? ($request !== null && TreeValidator::isSafeUrl($url, allowMailtoTel: false, allowFragmentOnly: true))
                        : TreeValidator::isSafeUrl($url, allowMailtoTel: false, allowFragmentOnly: false)
                );

            $resolvedItemUrl = null;
            if ($hasNavigableUrl) {
                $candidateUrl = $url;
                if ($isQueryOnly && $request !== null) {
                    $hashPos = strpos($candidateUrl, '#');
                    $cleanQuery = $hashPos === false ? $candidateUrl : substr($candidateUrl, 0, $hashPos);
                    $rawBasePath = $request->getBaseUrl() . $request->getPathInfo();
                    $safeBasePath = (preg_match('//u', $rawBasePath) === 1 && preg_match('/[\x00-\x1F\x7F]/', $rawBasePath) !== 1)
                        ? '/' . ltrim(str_replace('\\', '/', $rawBasePath), '/')
                        : '/';
                    $candidateUrl = ($origin !== '' ? $origin : '') . $safeBasePath . $cleanQuery;
                } elseif ($origin !== '' && str_starts_with($candidateUrl, '/')) {
                    $candidateUrl = $origin . $candidateUrl;
                } elseif ($origin !== '' && preg_match('/^https?:\/\//i', $candidateUrl) !== 1) {
                    $candidateUrl = $origin . '/' . ltrim($candidateUrl, '/');
                }

                if (mb_strlen($candidateUrl, 'UTF-8') <= TreeValidator::MAX_URL_LENGTH) {
                    $resolvedItemUrl = $candidateUrl;
                }
            }

            // Schema.org / Google BreadcrumbList requires "item" on every non-final ListItem.
            if ($resolvedItemUrl === null && $index !== $lastIndex) {
                continue;
            }

            ++$position;
            $entry = [
                '@type' => 'ListItem',
                'position' => $position,
                'name' => $node->label,
            ];

            if ($resolvedItemUrl !== null) {
                $entry['item'] = $resolvedItemUrl;
            }
            $itemList[] = $entry;
        }

        if ($itemList === []) {
            return '';
        }

        $json = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $itemList,
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE);

        if (!is_string($json)) {
            return '';
        }

        return '<script type="application/ld+json">' . $json . '</script>';
    }

    public function isNodeActive(MenuItemNode $node, bool $includeChildren = true): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return false;
        }

        $this->syncActiveRequest($request);
        if (
            $this->activeRequestSnapshot !== null
            && (
                $this->activeRequestSnapshot['requestUri'] !== $request->getRequestUri()
                || $this->activeRequestSnapshot['pathInfo'] !== $request->getPathInfo()
                || $this->activeRequestSnapshot['queryParams'] !== $request->query->all()
            )
        ) {
            $this->activeCheckCache = new \WeakMap();
            $this->activeRequestSnapshot = null;
        }

        $slot = $includeChildren ? 1 : 0;
        $cached = $this->activeCheckCache[$node] ?? [];
        if (array_key_exists($slot, $cached)) {
            return $cached[$slot];
        }

        $snapshot = $this->getRequestSnapshot($request);
        if ($snapshot === null) {
            $cached[$slot] = false;
            $this->activeCheckCache[$node] = $cached;

            return false;
        }

        $selfMatched = array_key_exists(0, $cached)
            ? $cached[0]
            : $this->matchesRequest($node->url, $snapshot);
        $cached[0] = $selfMatched;

        $matched = $selfMatched;
        if ($selfMatched) {
            $cached[1] = true;
        } elseif ($includeChildren) {
            foreach ($node->children as $child) {
                if ($this->isNodeActive($child, true)) {
                    $matched = true;
                    break;
                }
            }
        }

        $cached[$slot] = $matched;
        $this->activeCheckCache[$node] = $cached;

        return $matched;
    }

    /**
     * @param array<mixed, mixed> $attributes
     *
     * @return array<string, string|bool>
     */
    private function filterSafeIconAttributes(array $attributes): array
    {
        $safe = [];
        foreach ($attributes as $key => $val) {
            if (count($safe) >= 24) {
                break;
            }
            if (!is_string($key)) {
                continue;
            }
            $lower = strtolower(trim($key));
            if ($lower === '' || str_starts_with($lower, 'on')) {
                continue;
            }
            if (preg_match('/^(?:class|width|height|role|id|title|focusable|fill|stroke|stroke-width|(?:data|aria)-[a-z0-9\-]{1,48})\z/', $lower) !== 1) {
                continue;
            }
            if (is_bool($val)) {
                if (str_starts_with($lower, 'aria-') || str_starts_with($lower, 'data-')) {
                    $safe[$lower] = $val;
                } elseif ($lower === 'focusable') {
                    $safe[$lower] = $val ? 'true' : 'false';
                }
                continue;
            }
            if (is_string($val) || is_int($val) || (is_float($val) && is_finite($val))) {
                $strVal = (string) $val;
                if (
                    preg_match('//u', $strVal) !== 1
                    || mb_strlen($strVal, 'UTF-8') > 512
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $strVal) === 1
                ) {
                    continue;
                }
                $safe[$lower] = $strVal;
            }
        }

        return $safe;
    }

    /**
     * Finds the deepest matching active ancestor-to-leaf trail (checking children before parents
     * so more specific query-parameterized child links take precedence over their parent path).
     *
     * @param list<MenuItemNode> $nodes
     * @param list<MenuItemNode> $trail
     */
    private function findActiveTrail(array $nodes, array &$trail): bool
    {
        foreach ($nodes as $node) {
            if ($node->children !== []) {
                $subTrail = [];
                if ($this->findActiveTrail($node->children, $subTrail)) {
                    $trail[] = $node;
                    foreach ($subTrail as $childNode) {
                        $trail[] = $childNode;
                    }

                    return true;
                }
            }

            if ($this->isNodeActive($node, false)) {
                $trail[] = $node;

                return true;
            }
        }

        return false;
    }

    private function syncActiveRequest(Request $request): void
    {
        if ($request !== $this->activeCacheRequest) {
            $this->requestMenuCache = [];
            $this->activeCheckCache = new \WeakMap();
            $this->activeCacheRequest = $request;
            $this->activeRequestSnapshot = null;
        }
    }

    private function resolveSafeRequestHost(Request $request): string
    {
        try {
            return strtolower($request->getHost());
        } catch (SuspiciousOperationException) {
            return '';
        }
    }

    /**
     * @return array{
     *     requestUri: string,
     *     pathInfo: string,
     *     normPath: string,
     *     decodedPath: string,
     *     host: string,
     *     scheme: string,
     *     port: int,
     *     baseCandidates: list<array{raw: string, decoded: string}>,
     *     queryParams: array<string, mixed>,
     * }|null
     */
    private function getRequestSnapshot(Request $request): ?array
    {
        if (
            $this->activeRequestSnapshot !== null
            && $this->activeRequestSnapshot['requestUri'] === $request->getRequestUri()
            && $this->activeRequestSnapshot['pathInfo'] === $request->getPathInfo()
            && $this->activeRequestSnapshot['queryParams'] === $request->query->all()
        ) {
            return $this->activeRequestSnapshot;
        }

        $currentPath = $request->getPathInfo();
        try {
            $currentHost = strtolower($request->getHost());
        } catch (SuspiciousOperationException) {
            return null;
        }
        if ($currentPath === '') {
            return null;
        }

        $baseCandidates = [];
        $baseUrl = rtrim($request->getBaseUrl(), '/');
        if ($baseUrl !== '') {
            $baseCandidates[] = [
                'raw' => $baseUrl,
                'decoded' => rtrim(rawurldecode($baseUrl), '/'),
            ];
        }
        $basePath = rtrim($request->getBasePath(), '/');
        if ($basePath !== '' && $basePath !== $baseUrl) {
            $baseCandidates[] = [
                'raw' => $basePath,
                'decoded' => rtrim(rawurldecode($basePath), '/'),
            ];
        }

        return $this->activeRequestSnapshot = [
            'requestUri' => $request->getRequestUri(),
            'pathInfo' => $currentPath,
            'normPath' => rtrim($currentPath, '/'),
            'decodedPath' => rtrim(rawurldecode($currentPath), '/'),
            'host' => $currentHost,
            'scheme' => strtolower($request->getScheme()),
            'port' => (int) $request->getPort(),
            'baseCandidates' => $baseCandidates,
            'queryParams' => $request->query->all(),
        ];
    }

    /**
     * @param array{
     *     normPath: string,
     *     decodedPath: string,
     *     host: string,
     *     scheme: string,
     *     port: int,
     *     baseCandidates: list<array{raw: string, decoded: string}>,
     *     queryParams: array<string, mixed>,
     * } $snapshot
     */
    private function matchesRequest(string $nodeUrl, array $snapshot): bool
    {
        $trimmed = trim($nodeUrl);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return false;
        }

        if (str_starts_with($trimmed, '?')) {
            $hashPos = strpos($trimmed, '#');
            $queryPart = $hashPos === false ? substr($trimmed, 1) : substr($trimmed, 1, $hashPos - 1);

            return $queryPart !== '' && $this->matchesQueryString($queryPart, $snapshot['queryParams']);
        }

        if (
            $trimmed[0] === '/'
            && !str_starts_with($trimmed, '//')
            && !str_contains($trimmed, '?')
            && !str_contains($trimmed, '#')
        ) {
            return $this->matchesNormalizedPath($trimmed, $snapshot);
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }

        $parsedScheme = $parts['scheme'] ?? null;
        if (is_string($parsedScheme) && $parsedScheme !== '' && !in_array(strtolower($parsedScheme), ['http', 'https'], true)) {
            return false;
        }

        $parsedHost = $parts['host'] ?? null;
        if (is_string($parsedHost) && $parsedHost !== '' && !$this->matchesOrigin($parts, $parsedHost, $parsedScheme, $snapshot)) {
            return false;
        }

        $parsedPath = $parts['path'] ?? null;
        if ($parsedPath === null && is_string($parsedHost) && $parsedHost !== '') {
            // Absolute root URL without trailing slash (e.g. "https://example.com").
            $parsedPath = '/';
        }

        if (!is_string($parsedPath) || $parsedPath === '' || !$this->matchesNormalizedPath($parsedPath, $snapshot)) {
            return false;
        }

        $parsedQuery = $parts['query'] ?? null;
        if (is_string($parsedQuery) && $parsedQuery !== '' && !$this->matchesQueryString($parsedQuery, $snapshot['queryParams'])) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, int|string>                      $parts
     * @param array{host: string, scheme: string, port: int} $snapshot
     */
    private function matchesOrigin(array $parts, string $parsedHost, ?string $parsedScheme, array $snapshot): bool
    {
        if (strtolower($parsedHost) !== $snapshot['host']) {
            return false;
        }

        $schemeLower = is_string($parsedScheme) && $parsedScheme !== '' ? strtolower($parsedScheme) : null;
        if ($schemeLower !== null && $schemeLower !== $snapshot['scheme']) {
            return false;
        }

        $effectiveScheme = $schemeLower ?? $snapshot['scheme'];
        $parsedPort = $parts['port'] ?? null;
        $linkPort = is_int($parsedPort) ? $parsedPort : ($effectiveScheme === 'https' ? 443 : 80);

        return $snapshot['port'] <= 0 || $linkPort === $snapshot['port'];
    }

    /**
     * @param array{
     *     normPath: string,
     *     decodedPath: string,
     *     baseCandidates: list<array{raw: string, decoded: string}>,
     * } $snapshot
     */
    private function matchesNormalizedPath(string $parsedPath, array $snapshot): bool
    {
        $normNodePath = rtrim($parsedPath, '/');
        if ($normNodePath === $snapshot['normPath']) {
            return true;
        }

        $decodedNodePath = rtrim(rawurldecode($parsedPath), '/');
        if ($decodedNodePath === $snapshot['decodedPath']) {
            return true;
        }

        foreach ($snapshot['baseCandidates'] as $candidate) {
            $strippedRaw = $this->stripBaseUrl($normNodePath, $candidate['raw']);
            if ($strippedRaw !== null && $strippedRaw === $snapshot['normPath']) {
                return true;
            }
            $strippedDecoded = $this->stripBaseUrl($decodedNodePath, $candidate['decoded']);
            if ($strippedDecoded !== null && $strippedDecoded === $snapshot['decodedPath']) {
                return true;
            }
        }

        return false;
    }

    private const int MAX_ACTIVE_QUERY_BYTES = 2048;
    private const int MAX_ACTIVE_QUERY_SEPARATORS = 64;
    private const int MAX_ACTIVE_QUERY_DEPTH = 8;

    /**
     * @param array<string, mixed> $actualParams
     */
    private function matchesQueryString(string $parsedQuery, array $actualParams): bool
    {
        if ($parsedQuery === '') {
            return true;
        }

        // Guard against PHP max_input_vars / max_input_nesting_level E_WARNING -> 500 ErrorException on storefront pages.
        if (
            \strlen($parsedQuery) > self::MAX_ACTIVE_QUERY_BYTES
            || substr_count($parsedQuery, '&') >= self::MAX_ACTIVE_QUERY_SEPARATORS
            || substr_count($parsedQuery, '[') > self::MAX_ACTIVE_QUERY_DEPTH
        ) {
            return false;
        }

        parse_str($parsedQuery, $expectedParams);
        foreach ($expectedParams as $key => $val) {
            if (!array_key_exists($key, $actualParams) || !$this->matchesQueryValue($val, $actualParams[$key])) {
                return false;
            }
        }

        return true;
    }

    private function matchesQueryValue(mixed $expected, mixed $actual, int $depth = 0): bool
    {
        if ($depth > self::MAX_ACTIVE_QUERY_DEPTH) {
            return false;
        }

        if (is_array($expected)) {
            if (!is_array($actual)) {
                return false;
            }
            foreach ($expected as $k => $v) {
                if (!array_key_exists($k, $actual) || !$this->matchesQueryValue($v, $actual[$k], $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        if (!is_string($expected)) {
            return false;
        }

        if (is_string($actual)) {
            return $actual === $expected;
        }

        if (is_int($actual) || (is_float($actual) && is_finite($actual))) {
            return (string) $actual === $expected;
        }

        if (is_bool($actual)) {
            return ($actual ? '1' : '0') === $expected;
        }

        return false;
    }

    private function resolveEffectiveLocale(?string $explicitLocale, ?Request $request): ?string
    {
        if ($explicitLocale !== null) {
            $trimmed = trim($explicitLocale);
            if ($trimmed === '' || preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $trimmed) !== 1) {
                return null;
            }

            return $trimmed;
        }

        $raw = $request?->getLocale();
        if ($raw === null || $raw === '' || preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $raw) !== 1) {
            return null;
        }

        return $raw;
    }

    private function stripBaseUrl(string $normalizedPath, string $normalizedBaseUrl): ?string
    {
        if ($normalizedPath === $normalizedBaseUrl) {
            return '';
        }

        if (str_starts_with($normalizedPath, $normalizedBaseUrl . '/')) {
            return substr($normalizedPath, strlen($normalizedBaseUrl));
        }

        return null;
    }

    private static function linearizeChannel(int $channel): float
    {
        $s = $channel / 255.0;

        return $s <= 0.03928 ? ($s / 12.92) : ((($s + 0.055) / 1.055) ** 2.4);
    }
}
