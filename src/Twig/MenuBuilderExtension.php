<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Twig;

use LiveUX\MenuBuilderBundle\Bridge\UxIcons\IconNameHelper;
use LiveUX\MenuBuilderBundle\Contract\IconProviderInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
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

    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly RequestStack $requestStack,
        private readonly ?IconProviderInterface $iconProvider = null,
    ) {
        $this->activeCheckCache = new \WeakMap();
    }

    public function reset(): void
    {
        $this->requestMenuCache = [];
        $this->activeCheckCache = new \WeakMap();
        $this->activeCacheRequest = null;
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
        ];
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
        if ($len === 3 || $len === 4) {
            $r = (int) hexdec($clean[0] . $clean[0]);
            $g = (int) hexdec($clean[1] . $clean[1]);
            $b = (int) hexdec($clean[2] . $clean[2]);
        } elseif ($len === 6 || $len === 8) {
            $r = (int) hexdec(substr($clean, 0, 2));
            $g = (int) hexdec(substr($clean, 2, 2));
            $b = (int) hexdec(substr($clean, 4, 2));
        } else {
            return '#ffffff';
        }

        $lum = (0.2126 * self::linearizeChannel($r))
            + (0.7152 * self::linearizeChannel($g))
            + (0.0722 * self::linearizeChannel($b));

        return $lum > 0.36 ? '#111827' : '#ffffff';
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
        if ($isCssClassIcon && preg_match('/^[a-zA-Z0-9 _-]{2,80}\z/', $trimmed) === 1) {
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

    public function getMenuEtag(string $code, ?string $locale = null): string
    {
        $resolvedLocale = $this->resolveEffectiveLocale($locale, $this->requestStack->getCurrentRequest());

        return $this->menuManager->getMenuEtag($code, $resolvedLocale);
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

        if ($request !== $this->activeCacheRequest) {
            $this->requestMenuCache = [];
            $this->activeCheckCache = new \WeakMap();
            $this->activeCacheRequest = $request;
        }

        $cacheKey = $code
            . "\0" . ($resolvedLocale ?? '*')
            . "\0" . $this->menuManager->getRuntimeVersion()
            . "\0" . $this->menuManager->getSecurityCacheContextKey();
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
        $template = isset($options['template']) && is_string($options['template']) && trim($options['template']) !== ''
            ? trim($options['template'])
            : (self::PRESET_TEMPLATES[$preset] ?? self::PRESET_TEMPLATES['navbar']);

        $items = $this->getMenuItems($code, $locale, $fallbackToRequestLocale);

        return $twig->render($template, [
            'code' => $code,
            'items' => $items,
            'options' => $options,
        ]);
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
        $origin = $request !== null ? $request->getSchemeAndHttpHost() : '';
        $itemList = [];
        $position = 0;

        foreach ($trail as $node) {
            if ($node->type === 'divider') {
                continue;
            }
            ++$position;
            $entry = [
                '@type' => 'ListItem',
                'position' => $position,
                'name' => $node->label,
            ];

            $url = trim($node->url);
            if ($url !== '' && TreeValidator::isSafeUrl($url, allowMailtoTel: false, allowFragmentOnly: false)) {
                if ($origin !== '' && str_starts_with($url, '/')) {
                    $url = $origin . $url;
                } elseif ($origin !== '' && !preg_match('/^https?:\/\//i', $url)) {
                    $url = $origin . '/' . ltrim($url, '/');
                }
                $entry['item'] = $url;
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
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG | \JSON_HEX_AMP);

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

        if ($request !== $this->activeCacheRequest) {
            $this->requestMenuCache = [];
            $this->activeCheckCache = new \WeakMap();
            $this->activeCacheRequest = $request;
        }

        $slot = $includeChildren ? 1 : 0;
        $cached = $this->activeCheckCache[$node] ?? [];
        if (array_key_exists($slot, $cached)) {
            return $cached[$slot];
        }

        $currentPath = $request->getPathInfo();
        $currentHost = strtolower($request->getHost());
        if ($currentPath === '') {
            $cached[$slot] = false;
            $this->activeCheckCache[$node] = $cached;

            return false;
        }

        $matched = $this->matchesRequest($node->url, $currentPath, $currentHost, $request);
        if (!$matched && $includeChildren) {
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
                $safe[$lower] = $val;
            } elseif (is_string($val) || is_int($val) || is_float($val)) {
                $safe[$lower] = (string) $val;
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

    private function matchesRequest(string $nodeUrl, string $currentPath, string $currentHost, Request $request): bool
    {
        $trimmed = trim($nodeUrl);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return false;
        }

        $parsedScheme = parse_url($trimmed, \PHP_URL_SCHEME);
        if (is_string($parsedScheme) && $parsedScheme !== '' && !in_array(strtolower($parsedScheme), ['http', 'https'], true)) {
            return false;
        }

        $parsedHost = parse_url($trimmed, \PHP_URL_HOST);
        if (is_string($parsedHost) && $parsedHost !== '' && strtolower($parsedHost) !== $currentHost) {
            return false;
        }

        $parsedPath = parse_url($trimmed, \PHP_URL_PATH);
        if ($parsedPath === null && is_string($parsedHost) && $parsedHost !== '') {
            // Absolute root URL without trailing slash (e.g. "https://example.com").
            $parsedPath = '/';
        }

        if (!is_string($parsedPath) || $parsedPath === '') {
            return false;
        }

        $normNodePath = rtrim($parsedPath, '/');
        $normCurrentPath = rtrim($currentPath, '/');
        $decodedNodePath = rtrim(rawurldecode($parsedPath), '/');
        $decodedCurrentPath = rtrim(rawurldecode($currentPath), '/');

        if ($normNodePath !== $normCurrentPath && $decodedNodePath !== $decodedCurrentPath) {
            $baseUrl = rtrim($request->getBaseUrl(), '/');
            $strippedMatch = false;
            if ($baseUrl !== '') {
                $decodedBase = rtrim(rawurldecode($baseUrl), '/');
                $strippedRaw = $this->stripBaseUrl($normNodePath, $baseUrl);
                $strippedDecoded = $this->stripBaseUrl($decodedNodePath, $decodedBase);
                $strippedMatch = ($strippedRaw !== null && $strippedRaw === $normCurrentPath)
                    || ($strippedDecoded !== null && $strippedDecoded === $decodedCurrentPath);
            }
            if (!$strippedMatch) {
                return false;
            }
        }

        $parsedQuery = parse_url($trimmed, \PHP_URL_QUERY);
        if (is_string($parsedQuery) && $parsedQuery !== '') {
            parse_str($parsedQuery, $expectedParams);
            $actualParams = $request->query->all();
            foreach ($expectedParams as $key => $val) {
                $actual = $actualParams[$key] ?? null;
                if ($actual !== $val) {
                    return false;
                }
            }
        }

        return true;
    }

    private function resolveEffectiveLocale(?string $explicitLocale, ?Request $request): ?string
    {
        if ($explicitLocale !== null) {
            $trimmed = trim($explicitLocale);

            return $trimmed === '' ? null : $trimmed;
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
