<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tree;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

final class TreeValidator
{
    private const array ALLOWED_TARGETS = ['_self', '_blank', '_parent', '_top'];
    private const array ALLOWED_BADGE_VARIANTS = ['new', 'promo', 'info', 'warning', 'neutral', 'dark', 'custom'];
    private const array ALLOWED_URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];
    private const array SAFE_EXACT_ATTRIBUTES = ['title', 'id', 'rel', 'download', 'hreflang', 'role', 'tabindex'];
    private const int DEFAULT_MAX_NODES = 500;
    private const int MAX_LABEL_LENGTH = 255;
    private const int MAX_URL_LENGTH = 2048;
    private const int MAX_CSS_CLASS_LENGTH = 255;
    private const int MAX_BADGE_LENGTH = 64;
    private const int MAX_ICON_LENGTH = 100;
    private const int MAX_EXPRESSION_LENGTH = 255;
    private const int MAX_ROUTE_LENGTH = 128;
    private const int MAX_ENTITY_ID_LENGTH = 128;
    private const int MAX_ATTRIBUTES_PER_NODE = 20;
    private const int MAX_ATTRIBUTE_VALUE_LENGTH = 512;
    private const int MAX_ROLES_PER_NODE = 20;

    /**
     * @param array<string, array<string, mixed>> $extraFields
     */
    public function __construct(
        private readonly int $maxNodes = self::DEFAULT_MAX_NODES,
        private readonly array $extraFields = [],
    ) {
    }

    /**
     * Checks whether a URL uses an allowed scheme or safe relative path (blocking protocol-relative //, \\, /\, \/).
     */
    public static function isSafeUrl(string $url, bool $allowMailtoTel = true, bool $allowFragmentOnly = true): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return true;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }
        if (str_starts_with($trimmed, '#')) {
            return $allowFragmentOnly;
        }

        $decoded = html_entity_decode($trimmed, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $normalized = preg_replace('/[\x00-\x20\x7F]+/', '', $decoded) ?? $decoded;

        if (
            str_starts_with($normalized, '//')
            || str_starts_with($normalized, '\\')
            || str_starts_with($normalized, '/\\')
        ) {
            return false;
        }

        if (str_starts_with($normalized, '/')) {
            return true;
        }

        // Check if a colon appears before the first '/', '?', or '#' (RFC 3986 scheme position).
        $firstDelimiter = strcspn($normalized, '/?#');
        $prefix = substr($normalized, 0, $firstDelimiter);
        if (!str_contains($prefix, ':')) {
            return true;
        }

        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+\-.]*):/', $prefix, $matches) !== 1) {
            return false;
        }

        $scheme = strtolower($matches[1]);
        if (!$allowMailtoTel && ($scheme === 'mailto' || $scheme === 'tel')) {
            return false;
        }

        if (!in_array($scheme, self::ALLOWED_URL_SCHEMES, true)) {
            return false;
        }

        if ($scheme === 'http' || $scheme === 'https') {
            return preg_match('/^https?:\/\/[^\\\\]/i', $trimmed) === 1
                && str_starts_with(strtolower($normalized), $scheme . '://');
        }

        return true;
    }

    /**
     * @param list<MenuItemNode> $items
     */
    public function validate(array $items, int $maxDepth = 4): void
    {
        if ($maxDepth < 1 || $maxDepth > 10) {
            throw new InvalidMenuTreeException('Menu maxDepth must be between 1 and 10.');
        }

        $seenIds = [];
        $nodeCount = 0;
        $this->validateLevel($items, 1, $maxDepth, $seenIds, $nodeCount);
    }

    public function assertValidCode(string $code): void
    {
        if (preg_match('/^[a-zA-Z0-9_\-]{1,120}\z/', $code) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid menu code "%s".', $code));
        }
    }

    public function assertValidLocale(?string $locale): void
    {
        if ($locale !== null && $locale !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,16}\z/', $locale) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid menu locale "%s".', $locale));
        }
    }

    /**
     * @param list<MenuItemNode>  $items
     * @param array<string, bool> $seenIds
     */
    private function validateLevel(array $items, int $depth, int $maxDepth, array &$seenIds, int &$nodeCount): void
    {
        if ($depth > $maxDepth) {
            throw new InvalidMenuTreeException(sprintf('Menu tree exceeds maximum depth of %d.', $maxDepth));
        }

        foreach ($items as $item) {
            ++$nodeCount;
            if ($nodeCount > $this->maxNodes) {
                throw new InvalidMenuTreeException(sprintf('Menu tree exceeds maximum allowed %d items.', $this->maxNodes));
            }

            $this->validateNode($item, $seenIds);

            if ($item->children !== []) {
                if ($item->type === 'divider') {
                    throw new InvalidMenuTreeException(sprintf('Divider menu item "%s" cannot have children.', $item->id));
                }
                $this->validateLevel($item->children, $depth + 1, $maxDepth, $seenIds, $nodeCount);
            }
        }
    }

    /**
     * @param array<string, bool> $seenIds
     */
    private function validateNode(MenuItemNode $node, array &$seenIds): void
    {
        if (preg_match('/^[a-zA-Z0-9_.\-:]{1,100}\z/', $node->id) !== 1) {
            throw new InvalidMenuTreeException('Menu item id must be 1 to 100 safe characters (letters, digits, _, ., -, :).');
        }

        if (preg_match('/^[a-zA-Z0-9_\-]{1,64}\z/', $node->type) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid menu item type "%s" on item "%s".', $node->type, $node->id));
        }

        if (isset($seenIds[$node->id])) {
            throw new InvalidMenuTreeException(sprintf('Duplicate menu item id "%s" detected.', $node->id));
        }
        $seenIds[$node->id] = true;

        $this->assertFieldLengths($node);
        $this->assertFieldFormats($node);
        $this->assertSafeUrl($node->url, $node->id);
        $this->assertSafeExtraUrls($node->extra, $node->id);
        $this->assertSafeAttributes($node->attributes, $node->id);
        $this->assertSafeRoles($node->roles, $node->id);
        $this->assertValidSchedule($node->visibleFrom, $node->visibleUntil, $node->id);
    }

    private function assertFieldLengths(MenuItemNode $node): void
    {
        if ($node->type !== 'divider' && (trim($node->label) === '' || mb_strlen($node->label) > self::MAX_LABEL_LENGTH)) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" label must be 1 to %d characters.', $node->id, self::MAX_LABEL_LENGTH));
        }
        if ($node->type === 'divider' && mb_strlen($node->label) > self::MAX_LABEL_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" label exceeds %d characters.', $node->id, self::MAX_LABEL_LENGTH));
        }

        if (mb_strlen($node->url) > self::MAX_URL_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" URL exceeds %d characters.', $node->id, self::MAX_URL_LENGTH));
        }

        if (mb_strlen($node->cssClass) > self::MAX_CSS_CLASS_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" CSS class exceeds %d characters.', $node->id, self::MAX_CSS_CLASS_LENGTH));
        }

        if ($node->badge !== null && mb_strlen($node->badge) > self::MAX_BADGE_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" badge exceeds %d characters.', $node->id, self::MAX_BADGE_LENGTH));
        }

        if ($node->icon !== null && mb_strlen($node->icon) > self::MAX_ICON_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" icon exceeds %d characters.', $node->id, self::MAX_ICON_LENGTH));
        }

        if ($node->route !== null && mb_strlen($node->route) > self::MAX_ROUTE_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" route exceeds %d characters.', $node->id, self::MAX_ROUTE_LENGTH));
        }

        if ($node->entityId !== null && mb_strlen($node->entityId) > self::MAX_ENTITY_ID_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" entityId exceeds %d characters.', $node->id, self::MAX_ENTITY_ID_LENGTH));
        }

        if ($node->visibilityExpression !== null && mb_strlen($node->visibilityExpression) > self::MAX_EXPRESSION_LENGTH) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" visibilityExpression exceeds %d characters.', $node->id, self::MAX_EXPRESSION_LENGTH));
        }
    }

    private function assertFieldFormats(MenuItemNode $node): void
    {
        $this->assertNoControlChars($node->label, 'label', $node->id);
        $this->assertNoControlChars($node->badge, 'badge', $node->id);
        $this->assertNoControlChars($node->route, 'route', $node->id);
        $this->assertNoControlChars($node->entityId, 'entityId', $node->id);

        if ($node->route !== null && $node->route !== '' && preg_match('/^[a-zA-Z0-9_.\-:]{1,128}\z/', $node->route) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid route name "%s" on menu item "%s".', $node->route, $node->id));
        }

        if (!in_array($node->target, self::ALLOWED_TARGETS, true)) {
            throw new InvalidMenuTreeException(sprintf('Invalid target "%s" on menu item "%s".', $node->target, $node->id));
        }

        if (!in_array($node->badgeVariant, self::ALLOWED_BADGE_VARIANTS, true)) {
            throw new InvalidMenuTreeException(sprintf('Invalid badge variant "%s" on menu item "%s".', $node->badgeVariant, $node->id));
        }

        if ($node->cssClass !== '' && preg_match('/^[a-zA-Z0-9_\- :\/\[\]]+\z/', $node->cssClass) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid CSS class on menu item "%s".', $node->id));
        }

        if ($node->icon !== null && $node->icon !== '' && (str_contains($node->icon, '..') || preg_match('/^[a-zA-Z0-9:_\- \.]+\z/', $node->icon) !== 1)) {
            throw new InvalidMenuTreeException(sprintf('Invalid icon on menu item "%s".', $node->id));
        }

        if ($node->badgeColor !== null && $node->badgeColor !== '' && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', $node->badgeColor) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid badgeColor "%s" on menu item "%s".', $node->badgeColor, $node->id));
        }
    }

    private function assertNoControlChars(?string $value, string $field, string $nodeId): void
    {
        if ($value !== null && $value !== '' && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidMenuTreeException(sprintf('Menu item "%s" %s contains invalid control characters.', $nodeId, $field));
        }
    }

    private function assertSafeUrl(string $url, string $nodeId): void
    {
        if (!self::isSafeUrl($url)) {
            throw new InvalidMenuTreeException(sprintf('Disallowed or protocol-relative URL on menu item "%s".', $nodeId));
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function assertSafeExtraUrls(array $extra, string $nodeId): void
    {
        $urlFieldRules = ['bannerUrl' => true, 'bannerImage' => false];
        foreach ($this->extraFields as $fieldName => $cfg) {
            if ($fieldName === '') {
                continue;
            }
            $type = is_string($cfg['type'] ?? null) ? $cfg['type'] : '';
            if ($type === 'url') {
                $urlFieldRules[$fieldName] ??= true;
            } elseif ($type === 'image') {
                $urlFieldRules[$fieldName] ??= false;
            }
        }

        foreach ($urlFieldRules as $urlField => $allowMailtoAndHash) {
            if (!isset($extra[$urlField]) || !is_string($extra[$urlField])) {
                continue;
            }
            $value = trim($extra[$urlField]);
            if (mb_strlen($value) > self::MAX_URL_LENGTH) {
                throw new InvalidMenuTreeException(sprintf('URL in extra.%s on menu item "%s" exceeds %d characters.', $urlField, $nodeId, self::MAX_URL_LENGTH));
            }
            if ($value !== '' && !self::isSafeUrl($value, $allowMailtoAndHash, $allowMailtoAndHash)) {
                throw new InvalidMenuTreeException(sprintf('Disallowed URL in extra.%s on menu item "%s".', $urlField, $nodeId));
            }
        }
    }

    /**
     * @param array<string, string> $attributes
     */
    private function assertSafeAttributes(array $attributes, string $nodeId): void
    {
        if (count($attributes) > self::MAX_ATTRIBUTES_PER_NODE) {
            throw new InvalidMenuTreeException(sprintf('Too many HTML attributes on menu item "%s".', $nodeId));
        }

        foreach ($attributes as $attrName => $attrVal) {
            $lower = strtolower($attrName);
            if (preg_match('/^[a-z][a-z0-9\-]{0,63}\z/', $lower) !== 1) {
                throw new InvalidMenuTreeException(sprintf('Invalid HTML attribute name "%s" on menu item "%s".', $attrName, $nodeId));
            }

            $isAllowedPrefix = preg_match('/^(?:data-|aria-)[a-z0-9\-]{1,58}\z/', $lower) === 1;
            $isAllowedExact = in_array($lower, self::SAFE_EXACT_ATTRIBUTES, true);

            if (!$isAllowedPrefix && !$isAllowedExact) {
                throw new InvalidMenuTreeException(sprintf('Disallowed HTML attribute "%s" on menu item "%s".', $attrName, $nodeId));
            }

            if (mb_strlen($attrVal) > self::MAX_ATTRIBUTE_VALUE_LENGTH) {
                throw new InvalidMenuTreeException(sprintf('Attribute "%s" value too long on menu item "%s".', $attrName, $nodeId));
            }

            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $attrVal) === 1) {
                throw new InvalidMenuTreeException(sprintf('Attribute "%s" contains invalid control characters on menu item "%s".', $attrName, $nodeId));
            }
        }
    }

    /**
     * @param list<string> $roles
     */
    private function assertSafeRoles(array $roles, string $nodeId): void
    {
        if (count($roles) > self::MAX_ROLES_PER_NODE) {
            throw new InvalidMenuTreeException(sprintf('Too many roles on menu item "%s".', $nodeId));
        }

        foreach ($roles as $role) {
            if (preg_match('/^[A-Z][A-Z0-9_]{1,63}\z/', $role) !== 1) {
                throw new InvalidMenuTreeException(sprintf('Invalid role "%s" on menu item "%s".', $role, $nodeId));
            }
        }
    }

    private function assertValidSchedule(?string $visibleFrom, ?string $visibleUntil, string $nodeId): void
    {
        $fromDate = $this->parseScheduleDate($visibleFrom, 'visibleFrom', $nodeId, false);
        $untilDate = $this->parseScheduleDate($visibleUntil, 'visibleUntil', $nodeId, true);

        if ($fromDate !== null && $untilDate !== null && $fromDate > $untilDate) {
            throw new InvalidMenuTreeException(sprintf('visibleFrom must be earlier than or equal to visibleUntil on menu item "%s".', $nodeId));
        }
    }

    private function parseScheduleDate(?string $raw, string $field, string $nodeId, bool $endOfDayIfDateOnly = false): ?\DateTimeImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?)?\z/', $trimmed, $m) !== 1) {
            throw new InvalidMenuTreeException(sprintf('Invalid %s datetime format on menu item "%s".', $field, $nodeId));
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidMenuTreeException(sprintf('Invalid calendar date in %s on menu item "%s".', $field, $nodeId));
        }

        $parseInput = ($endOfDayIfDateOnly && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $trimmed) === 1)
            ? $trimmed . ' 23:59:59.999999'
            : $trimmed;

        try {
            return new \DateTimeImmutable($parseInput);
        } catch (\Throwable) {
            throw new InvalidMenuTreeException(sprintf('Unparseable %s datetime on menu item "%s".', $field, $nodeId));
        }
    }
}
