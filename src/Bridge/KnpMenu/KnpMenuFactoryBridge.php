<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Bridge\KnpMenu;

use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class KnpMenuFactoryBridge
{
    private const array SAFE_EXACT_ATTRIBUTES = ['title', 'id', 'download', 'hreflang', 'role', 'tabindex'];
    private const array ALLOWED_TARGETS = ['_self', '_blank', '_parent', '_top'];

    public function __construct(
        private FactoryInterface $factory,
        private MenuManager $menuManager,
        private ?RequestStack $requestStack = null,
    ) {
    }

    /**
     * @param array<string, mixed> $rootOptions
     */
    public function createMenu(string $code, ?string $locale = null, array $rootOptions = [], bool $fallbackToRequestLocale = true): ItemInterface
    {
        $effectiveLocale = null;
        if ($locale !== null) {
            $trimmedLocale = trim($locale);
            if ($trimmedLocale !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $trimmedLocale) === 1) {
                $effectiveLocale = $trimmedLocale;
            }
        } elseif ($fallbackToRequestLocale) {
            $raw = $this->requestStack?->getCurrentRequest()?->getLocale();
            if ($raw !== null && $raw !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $raw) === 1) {
                $effectiveLocale = $raw;
            }
        }
        $items = $this->menuManager->getRenderableItems($code, $effectiveLocale);

        $root = $this->factory->createItem($code, $rootOptions);
        $this->addChildren($root, $items);

        return $root;
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function addChildren(ItemInterface $parent, array $nodes): void
    {
        foreach ($nodes as $node) {
            $isStructural = $node->type === 'divider' || $node->type === 'heading';
            $extras = [
                'icon' => $node->icon,
                'badge' => $node->badge,
                'badgeVariant' => $node->badgeVariant,
                'badgeColor' => $node->badgeColor,
                'type' => $node->type,
                'entityId' => $node->entityId,
                'route' => $node->route,
                'routeParams' => $node->routeParams,
                'hideOnMobile' => $node->hideOnMobile,
                'hideOnDesktop' => $node->hideOnDesktop,
                'syncLabel' => $node->syncLabel,
                'syncBadge' => $node->syncBadge,
                'dynamic' => $node->dynamic,
                'extra' => $node->extra,
                'safe_label' => false,
            ];
            if (!$isStructural && $node->route !== null && $node->route !== '') {
                $extras['routes'] = [
                    ['route' => $node->route, 'parameters' => $node->routeParams],
                ];
            }

            $trimmedUrl = trim($node->url);
            $safeUri = ($trimmedUrl !== '' && mb_strlen($trimmedUrl, 'UTF-8') <= TreeValidator::MAX_URL_LENGTH && TreeValidator::isSafeUrl($trimmedUrl))
                ? $trimmedUrl
                : '#';
            $options = [
                'label' => $node->type === 'divider' ? '' : $node->label,
                'uri' => $isStructural ? null : $safeUri,
                'attributes' => $this->buildItemAttributes($node),
                'linkAttributes' => $isStructural ? [] : $this->buildLinkAttributes($node),
                'extras' => $extras,
            ];

            $childKey = $this->resolveUniqueChildKey($parent, $node->id);
            $child = $parent->addChild($childKey, $options);
            if ($node->type !== 'divider' && $node->children !== []) {
                $this->addChildren($child, $node->children);
            }
        }
    }

    private function resolveUniqueChildKey(ItemInterface $parent, string $desiredKey): string
    {
        if ($parent->getChild($desiredKey) === null) {
            return $desiredKey;
        }

        $suffix = 2;
        while ($parent->getChild($desiredKey . '_' . $suffix) !== null) {
            ++$suffix;
        }

        return $desiredKey . '_' . $suffix;
    }

    /**
     * @return array<string, string>
     */
    private function buildItemAttributes(MenuItemNode $node): array
    {
        $attrs = [];
        $classes = [];
        if ($node->cssClass !== '') {
            $classes[] = $node->cssClass;
        }
        if ($node->type === 'divider') {
            $classes[] = 'lmb-nav-divider';
            $attrs['role'] = 'separator';
        } elseif ($node->type === 'heading') {
            $classes[] = 'lmb-nav-heading';
        }
        if ($node->hideOnMobile) {
            $classes[] = 'lmb-hide-mobile';
        }
        if ($node->hideOnDesktop) {
            $classes[] = 'lmb-hide-desktop';
        }
        if ($classes !== []) {
            $attrs['class'] = implode(' ', $classes);
        }

        return $attrs;
    }

    /**
     * @return array<string, string>
     */
    private function buildLinkAttributes(MenuItemNode $node): array
    {
        $attrs = [];
        if ($node->target !== '_self' && in_array($node->target, self::ALLOWED_TARGETS, true)) {
            $attrs['target'] = $node->target;
        }

        $relTokens = [];
        foreach ($node->attributes as $name => $value) {
            $lower = strtolower((string) $name);
            if ($lower === 'rel') {
                foreach (preg_split('/\s+/', trim($value)) ?: [] as $token) {
                    if ($token !== '') {
                        $relTokens[strtolower($token)] = strtolower($token);
                    }
                }
                continue;
            }

            $isSafePrefix = preg_match('/^(?:data-|aria-)[a-z0-9\-]{1,58}\z/', $lower) === 1;
            $isSafeExact = in_array($lower, self::SAFE_EXACT_ATTRIBUTES, true);
            if ($isSafePrefix || $isSafeExact) {
                $attrs[$lower] = $value;
            }
        }

        if ($node->target === '_blank') {
            $relTokens['noopener'] = 'noopener';
            $relTokens['noreferrer'] = 'noreferrer';
        }

        if ($relTokens !== []) {
            $attrs['rel'] = implode(' ', array_values($relTokens));
        }

        return $attrs;
    }
}
