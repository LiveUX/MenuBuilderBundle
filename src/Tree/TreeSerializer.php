<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Tree;

use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;

final class TreeSerializer
{
    private const int MAX_DENORMALIZE_DEPTH = 12;
    private const int MAX_DENORMALIZE_NODES = 1000;
    private const int MAX_DENORMALIZE_LIST_ITEMS = 64;
    private const int MAX_DENORMALIZE_MAP_ENTRIES = 64;
    private const array FORBIDDEN_MAP_KEYS = ['__proto__', 'constructor', 'prototype'];

    /**
     * @param array<mixed, mixed> $rawItems
     *
     * @return list<MenuItemNode>
     */
    public function denormalizeItems(array $rawItems, int $currentDepth = 1): array
    {
        $nodeCount = 0;

        return $this->denormalizeLevel($rawItems, $currentDepth, $nodeCount);
    }

    /**
     * @param list<MenuItemNode> $items
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeItems(array $items): array
    {
        return array_map(static fn (MenuItemNode $node): array => $node->toArray(), $items);
    }

    /**
     * @param array<mixed, mixed> $rawItems
     *
     * @return list<MenuItemNode>
     */
    private function denormalizeLevel(array $rawItems, int $currentDepth, int &$nodeCount): array
    {
        if ($currentDepth > self::MAX_DENORMALIZE_DEPTH) {
            throw new InvalidMenuTreeException(sprintf('Raw menu JSON exceeds maximum structural depth of %d.', self::MAX_DENORMALIZE_DEPTH));
        }

        if (!array_is_list($rawItems)) {
            throw new InvalidMenuTreeException('Menu items collection must be a JSON list.');
        }

        $result = [];

        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                throw new InvalidMenuTreeException('Each menu item entry must be an object.');
            }

            ++$nodeCount;
            if ($nodeCount > self::MAX_DENORMALIZE_NODES) {
                throw new InvalidMenuTreeException(sprintf('Raw menu JSON exceeds maximum allowed %d items.', self::MAX_DENORMALIZE_NODES));
            }

            $result[] = $this->denormalizeNode($rawItem, $currentDepth, $nodeCount);
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function denormalizeNode(array $data, int $currentDepth, int &$nodeCount): MenuItemNode
    {
        if (array_key_exists('children', $data) && $data['children'] !== null && !is_array($data['children'])) {
            throw new InvalidMenuTreeException('Menu item "children" field must be a JSON list.');
        }
        $rawChildren = isset($data['children']) && is_array($data['children']) ? $data['children'] : [];
        $rawId = isset($data['id']) && is_scalar($data['id']) ? trim((string) $data['id']) : '';
        $id = $rawId !== '' ? $rawId : $this->generateId();

        return new MenuItemNode(
            id: $id,
            type: $this->readString($data, 'type', 'custom'),
            label: $this->readString($data, 'label', ''),
            url: $this->readString($data, 'url', ''),
            route: $this->readNullableString($data, 'route'),
            routeParams: $this->readScalarMap($data, 'routeParams', 20, 255),
            entityId: $this->readNullableString($data, 'entityId'),
            target: $this->readString($data, 'target', '_self'),
            icon: $this->readNullableString($data, 'icon'),
            badge: $this->readNullableString($data, 'badge'),
            badgeVariant: $this->readString($data, 'badgeVariant', 'new'),
            cssClass: $this->readString($data, 'cssClass', ''),
            visible: $this->readBool($data, 'visible', true),
            roles: $this->readStringList($data, 'roles'),
            attributes: $this->readStringMap($data, 'attributes'),
            extra: $this->readScalarMap($data, 'extra', 30, 4096),
            children: $rawChildren !== [] ? $this->denormalizeLevel($rawChildren, $currentDepth + 1, $nodeCount) : [],
            visibleFrom: $this->readNullableString($data, 'visibleFrom'),
            visibleUntil: $this->readNullableString($data, 'visibleUntil'),
            hideOnMobile: $this->readBool($data, 'hideOnMobile', false),
            hideOnDesktop: $this->readBool($data, 'hideOnDesktop', false),
            syncLabel: $this->readBool($data, 'syncLabel', false),
            dynamic: $this->readBool($data, 'dynamic', false),
            syncBadge: $this->readBool($data, 'syncBadge', false),
            badgeColor: $this->readNullableString($data, 'badgeColor'),
            visibilityExpression: $this->readNullableString($data, 'visibilityExpression'),
        );
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function readBool(array $data, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        $value = $data[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return $default;
            }
            $parsed = filter_var($trimmed, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $default;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function readString(array $data, string $key, string $default): string
    {
        if (!isset($data[$key]) || !is_scalar($data[$key])) {
            return $default;
        }

        return trim((string) $data[$key]);
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function readNullableString(array $data, string $key): ?string
    {
        if (!isset($data[$key]) || !is_scalar($data[$key])) {
            return null;
        }

        $value = trim((string) $data[$key]);

        return $value === '' ? null : $value;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return list<string>
     */
    private function readStringList(array $data, string $key): array
    {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return [];
        }

        $values = [];
        foreach ($data[$key] as $item) {
            if (count($values) >= self::MAX_DENORMALIZE_LIST_ITEMS) {
                break;
            }
            if (is_scalar($item)) {
                $trimmed = trim((string) $item);
                if ($trimmed !== '') {
                    $values[] = mb_substr($trimmed, 0, 128);
                }
            }
        }

        return $values;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return array<string, string>
     */
    private function readStringMap(array $data, string $key): array
    {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return [];
        }

        $map = [];
        foreach ($data[$key] as $attrKey => $attrVal) {
            if (count($map) >= self::MAX_DENORMALIZE_MAP_ENTRIES) {
                break;
            }
            if (!is_string($attrKey) || !is_scalar($attrVal)) {
                continue;
            }
            $lowerKey = strtolower($attrKey);
            if ($lowerKey === '' || mb_strlen($lowerKey) > 64 || in_array($lowerKey, self::FORBIDDEN_MAP_KEYS, true)) {
                continue;
            }
            $map[$lowerKey] = mb_substr((string) $attrVal, 0, 1024);
        }

        return $map;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return array<string, string|int|float|bool|null>
     */
    private function readScalarMap(array $data, string $key, int $maxKeys, int $maxValueLength = 255): array
    {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            return [];
        }

        $map = [];
        foreach ($data[$key] as $k => $v) {
            if (count($map) >= $maxKeys) {
                break;
            }
            $keyStr = (string) $k;
            if ($keyStr === '' || mb_strlen($keyStr) > 64 || in_array(strtolower($keyStr), self::FORBIDDEN_MAP_KEYS, true)) {
                continue;
            }
            if (is_float($v) && !is_finite($v)) {
                throw new InvalidMenuTreeException(sprintf('Non-finite numeric value in "%s.%s" is not allowed.', $key, $keyStr));
            }
            if ($v === null || is_scalar($v)) {
                $map[$keyStr] = is_string($v) ? mb_substr($v, 0, $maxValueLength) : $v;
            }
        }

        return $map;
    }

    private function generateId(): string
    {
        return 'item_' . bin2hex(random_bytes(6));
    }
}
