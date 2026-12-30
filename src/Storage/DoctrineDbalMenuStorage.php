<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\IndexEditor;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\PrimaryKeyConstraintEditor;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use Symfony\Contracts\Service\ResetInterface;

final class DoctrineDbalMenuStorage implements MenuStorageInterface, ResetInterface
{
    private bool $schemaEnsured = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly TreeSerializer $serializer,
        private readonly string $tablePrefix = 'liveux_mb_',
        private readonly bool $autoCreateTables = true,
    ) {
        if (preg_match('/^(?:[a-zA-Z_][a-zA-Z0-9_]{0,31})?\z/', $this->tablePrefix) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid SQL table prefix "%s".', $this->tablePrefix));
        }
    }

    public function reset(): void
    {
        $this->schemaEnsured = false;
    }

    public function find(string $code, ?string $locale = null): ?MenuDefinition
    {
        $expectedLocale = $locale ?? '';
        $row = $this->runWithSchemaRetry(
            fn (): array|false => $this->connection->fetchAssociative(
                sprintf('SELECT * FROM %s WHERE code = :code AND locale = :locale', $this->tableName()),
                ['code' => $code, 'locale' => $expectedLocale],
            ),
        );

        if ($row === false || ($row['code'] ?? null) !== $code || $this->normalizeRowLocale($row) !== $expectedLocale) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function findAll(?string $locale = null): array
    {
        $rows = $this->runWithSchemaRetry(function () use ($locale): array {
            if ($locale === null) {
                return $this->connection->fetchAllAssociative(
                    sprintf('SELECT * FROM %s ORDER BY name ASC', $this->tableName()),
                );
            }

            $fetched = $this->connection->fetchAllAssociative(
                sprintf('SELECT * FROM %s WHERE locale = :locale ORDER BY name ASC', $this->tableName()),
                ['locale' => $locale],
            );

            return array_values(array_filter(
                $fetched,
                fn (array $row): bool => $this->normalizeRowLocale($row) === $locale,
            ));
        });

        return array_map(fn (array $row): MenuDefinition => $this->hydrateRow($row), $rows);
    }

    /**
     * Loads all stored menus while omitting historical revision snapshots (`metadata['revisions']`)
     * from SQL transfer and hydration so bulk link, icon, and media-usage scans use minimal memory.
     *
     * @return list<MenuDefinition>
     */
    public function findAllForInspection(bool $includeDraftMetadata = false): array
    {
        $rows = $this->runWithSchemaRetry(function () use ($includeDraftMetadata): array {
            if (!$includeDraftMetadata) {
                return $this->connection->fetchAllAssociative(
                    sprintf(
                        'SELECT id, code, locale, name, max_depth, items_json, NULL AS metadata_json, updated_at FROM %s ORDER BY name ASC',
                        $this->tableName(),
                    ),
                );
            }

            return $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT id, code, locale, name, max_depth, items_json, CASE WHEN metadata_json LIKE :has_draft_summary OR ((metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :draft_needle) THEN metadata_json ELSE NULL END AS metadata_json, updated_at FROM %s ORDER BY name ASC',
                    $this->tableName(),
                ),
                [
                    'has_draft_summary' => '{"_summary":%"hasDraft":true%',
                    'summary_prefix' => '{"_summary":%',
                    'draft_needle' => '%"draft"%',
                ],
            );
        });

        return array_map(function (array $row) use ($includeDraftMetadata): MenuDefinition {
            $definition = $this->hydrateRow($row);
            if ($includeDraftMetadata && isset($definition->metadata['revisions'])) {
                $trimmedMeta = $definition->metadata;
                unset($trimmedMeta['revisions']);

                return $definition->withMetadata($trimmedMeta);
            }

            return $definition;
        }, $rows);
    }

    /**
     * Fetches menus for a single code across multiple locales in one SQL query.
     *
     * @param list<string> $locales
     *
     * @return array<string, MenuDefinition> keyed by locale string
     */
    public function findByCodeAndLocales(string $code, array $locales): array
    {
        $uniqueLocales = array_values(array_unique($locales));
        if ($uniqueLocales === []) {
            return [];
        }

        $placeholders = [];
        $params = ['code' => $code];
        foreach ($uniqueLocales as $index => $locale) {
            $paramName = 'loc_' . $index;
            $placeholders[] = ':' . $paramName;
            $params[$paramName] = $locale;
        }

        $rows = $this->runWithSchemaRetry(
            fn (): array => $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT * FROM %s WHERE code = :code AND locale IN (%s)',
                    $this->tableName(),
                    implode(', ', $placeholders),
                ),
                $params,
            ),
        );

        $allowedLocales = array_fill_keys($uniqueLocales, true);
        $menus = [];
        foreach ($rows as $row) {
            $rowLocale = $this->normalizeRowLocale($row);
            if (($row['code'] ?? null) !== $code || !isset($allowedLocales[$rowLocale])) {
                continue;
            }
            $definition = $this->hydrateRow($row);
            $menus[$definition->locale ?? ''] = $definition;
        }

        return $menus;
    }

    public function save(MenuDefinition $menu): void
    {
        $now = ($menu->updatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        $localeKey = $menu->locale ?? '';
        $jsonFlags = $this->jsonEncodeFlags();
        $itemsJson = json_encode($menu->items, $jsonFlags);
        $metaJson = $this->encodeMetadataJson($menu, $jsonFlags);

        $rowPayload = [
            'name' => $this->sanitizeStoredName($menu->name),
            'max_depth' => min(10, max(1, $menu->maxDepth)),
            'items_json' => $itemsJson,
            'metadata_json' => $metaJson,
            'updated_at' => $now,
        ];

        $this->runWithSchemaRetry(function () use ($menu, $localeKey, $rowPayload): void {
            $this->upsertRow($menu->code, $localeKey, $rowPayload);
        });
    }

    /**
     * Atomically inserts a brand-new menu row without overwriting if a concurrent request created it first.
     */
    public function insertIfAbsent(MenuDefinition $menu): bool
    {
        $now = ($menu->updatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        $localeKey = $menu->locale ?? '';
        $jsonFlags = $this->jsonEncodeFlags();
        $itemsJson = json_encode($menu->items, $jsonFlags);
        $metaJson = $this->encodeMetadataJson($menu, $jsonFlags);

        $rowPayload = [
            'name' => $this->sanitizeStoredName($menu->name),
            'max_depth' => min(10, max(1, $menu->maxDepth)),
            'items_json' => $itemsJson,
            'metadata_json' => $metaJson,
            'updated_at' => $now,
        ];

        return $this->runWithSchemaRetry(function () use ($menu, $localeKey, $rowPayload): bool {
            $useSavepoint = $this->connection->isTransactionActive()
                && $this->connection->getDatabasePlatform()->supportsSavepoints();
            $savepoint = 'liveux_mb_new_' . bin2hex(random_bytes(4));
            if ($useSavepoint) {
                $this->connection->createSavepoint($savepoint);
            }

            try {
                $this->connection->insert($this->tableName(), array_merge([
                    'code' => $menu->code,
                    'locale' => $localeKey,
                ], $rowPayload));

                if ($useSavepoint) {
                    $this->releaseSavepointSafely($savepoint);
                }

                return true;
            } catch (UniqueConstraintViolationException) {
                if ($useSavepoint && $this->connection->isTransactionActive()) {
                    $this->rollbackAndReleaseSavepoint($savepoint);
                }
                $this->findExactRowIdOrRejectCaseCollision($menu->code, $localeKey, lockingRead: true);

                return false;
            } catch (\Throwable $e) {
                if ($useSavepoint && $this->connection->isTransactionActive()) {
                    $this->rollbackAndReleaseSavepoint($savepoint);
                }

                throw $e;
            }
        });
    }

    public function delete(string $code, ?string $locale = null): void
    {
        $expectedLocale = $locale ?? '';
        $this->runWithSchemaRetry(function () use ($code, $expectedLocale): void {
            $rows = $this->connection->fetchAllAssociative(
                sprintf('SELECT id, code, locale FROM %s WHERE code = :code AND locale = :locale', $this->tableName()),
                ['code' => $code, 'locale' => $expectedLocale],
            );
            $ids = [];
            foreach ($rows as $row) {
                if (($row['code'] ?? null) === $code && $this->normalizeRowLocale($row) === $expectedLocale && (is_int($row['id'] ?? null) || is_string($row['id'] ?? null))) {
                    $ids[] = $row['id'];
                }
            }
            $this->deleteRowsByIds($ids);
        });
    }

    /**
     * @return non-empty-string
     */
    public function tableName(): string
    {
        return $this->tablePrefix . 'menus';
    }

    /**
     * Lightweight published-menu check (checking localized + global fallback without fetching items_json
     * or transferring historical revision/draft metadata payloads).
     */
    public function hasPublishedMenu(string $code, ?string $locale = null): bool
    {
        $locales = $locale !== null && $locale !== '' ? [$locale, ''] : [''];
        $rows = $this->runWithSchemaRetry(function () use ($code, $locales): array {
            $subExpr = $this->connection->getDatabasePlatform()->getSubstringExpression('metadata_json', '1', '200');
            if (count($locales) === 1) {
                return $this->connection->fetchAllAssociative(
                    sprintf(
                        'SELECT code, locale, %s AS meta_head, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :never_published THEN metadata_json ELSE NULL END AS metadata_json FROM %s WHERE code = :code AND locale = :locale',
                        $subExpr,
                        $this->tableName(),
                    ),
                    [
                        'code' => $code,
                        'locale' => $locales[0],
                        'summary_prefix' => '{"_summary":%',
                        'never_published' => '%"neverPublished"%',
                    ],
                );
            }

            return $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT code, locale, %s AS meta_head, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :never_published THEN metadata_json ELSE NULL END AS metadata_json FROM %s WHERE code = :code AND locale IN (:loc_0, :loc_1)',
                    $subExpr,
                    $this->tableName(),
                ),
                [
                    'code' => $code,
                    'loc_0' => $locales[0],
                    'loc_1' => $locales[1],
                    'summary_prefix' => '{"_summary":%',
                    'never_published' => '%"neverPublished"%',
                ],
            );
        });

        foreach ($rows as $row) {
            if (($row['code'] ?? null) !== $code || !in_array($this->normalizeRowLocale($row), $locales, true)) {
                continue;
            }
            if (!$this->isRowNeverPublished($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the published menu record for storefront rendering in a single SQL query (including
     * localized-to-global fallback) while omitting historical revision/draft metadata payloads.
     */
    public function findPublishedForRender(string $code, ?string $locale = null): ?MenuDefinition
    {
        $locales = $locale !== null && $locale !== '' ? [$locale, ''] : [''];
        $rows = $this->runWithSchemaRetry(function () use ($code, $locales): array {
            $subExpr = $this->connection->getDatabasePlatform()->getSubstringExpression('metadata_json', '1', '200');
            if (count($locales) === 1) {
                return $this->connection->fetchAllAssociative(
                    sprintf(
                        'SELECT id, code, locale, name, max_depth, items_json, %s AS meta_head, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :never_published THEN metadata_json ELSE NULL END AS metadata_json, updated_at FROM %s WHERE code = :code AND locale = :locale',
                        $subExpr,
                        $this->tableName(),
                    ),
                    [
                        'code' => $code,
                        'locale' => $locales[0],
                        'summary_prefix' => '{"_summary":%',
                        'never_published' => '%"neverPublished"%',
                    ],
                );
            }

            return $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT id, code, locale, name, max_depth, items_json, %s AS meta_head, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :never_published THEN metadata_json ELSE NULL END AS metadata_json, updated_at FROM %s WHERE code = :code AND locale IN (:loc_0, :loc_1)',
                    $subExpr,
                    $this->tableName(),
                ),
                [
                    'code' => $code,
                    'loc_0' => $locales[0],
                    'loc_1' => $locales[1],
                    'summary_prefix' => '{"_summary":%',
                    'never_published' => '%"neverPublished"%',
                ],
            );
        });

        $matchedByLocale = [];
        foreach ($rows as $row) {
            $rowLocale = $this->normalizeRowLocale($row);
            if (($row['code'] ?? null) !== $code || !in_array($rowLocale, $locales, true)) {
                continue;
            }
            if ($this->isRowNeverPublished($row)) {
                continue;
            }
            $row['metadata_json'] = null;
            $matchedByLocale[$rowLocale] = $row;
        }

        foreach ($locales as $candidateLocale) {
            if (isset($matchedByLocale[$candidateLocale])) {
                return $this->hydrateRow($matchedByLocale[$candidateLocale]);
            }
        }

        return null;
    }

    /**
     * Evaluates whether a projected row is an unpublished draft (`neverPublished === true`)
     * using the 200-char `_summary` header fast path with legacy `metadata_json` fallback.
     *
     * @param array<string, mixed> $row
     */
    private function isRowNeverPublished(array $row): bool
    {
        $fastSummary = self::extractSummaryFromMetaHead(is_string($row['meta_head'] ?? null) ? $row['meta_head'] : null);
        if ($fastSummary !== null) {
            return $fastSummary['neverPublished'];
        }

        $metaRaw = $row['metadata_json'] ?? null;
        if (!is_string($metaRaw) || !str_contains($metaRaw, '"neverPublished"')) {
            return false;
        }

        $decoded = json_decode($metaRaw, true, 32);

        return is_array($decoded) && ($decoded['neverPublished'] ?? false) === true;
    }

    /**
     * Fetches display name and maxDepth of the first persisted variant of a menu code
     * (preferring the global variant across all SQL dialects, including Oracle where '' is NULL)
     * without transferring or decoding items_json or metadata_json across the catalog.
     *
     * @return array{name: string, maxDepth: int}|null
     */
    public function findFirstSiblingDefaults(string $code): ?array
    {
        $rows = $this->runWithSchemaRetry(
            fn (): array => $this->connection->fetchAllAssociative(
                sprintf(
                    "SELECT code, name, max_depth FROM %s WHERE code = :code ORDER BY CASE WHEN locale IS NULL OR locale = '' THEN 0 ELSE 1 END ASC, locale ASC",
                    $this->tableName(),
                ),
                ['code' => $code],
            ),
        );

        foreach ($rows as $row) {
            if (($row['code'] ?? null) !== $code) {
                continue;
            }
            $name = is_string($row['name'] ?? null) && $row['name'] !== '' ? $row['name'] : $code;
            $rawDepth = $row['max_depth'] ?? 4;
            $maxDepth = is_numeric($rawDepth) ? min(10, max(1, (int) $rawDepth)) : 4;

            return ['name' => $name, 'maxDepth' => $maxDepth];
        }

        return null;
    }

    /**
     * Lightweight existence check across all locales for a menu code without hydrating JSON.
     */
    public function hasCode(string $code): bool
    {
        $rows = $this->runWithSchemaRetry(
            fn (): array => $this->connection->fetchFirstColumn(
                sprintf('SELECT code FROM %s WHERE code = :code', $this->tableName()),
                ['code' => $code],
            ),
        );

        return in_array($code, $rows, true);
    }

    /**
     * Deletes all locale variants for a menu code using chunked bulk SQL deletes while preserving case sensitivity.
     */
    public function deleteByCode(string $code): int
    {
        return $this->runWithSchemaRetry(function () use ($code): int {
            $rows = $this->connection->fetchAllAssociative(
                sprintf('SELECT id, code FROM %s WHERE code = :code', $this->tableName()),
                ['code' => $code],
            );
            $ids = [];
            foreach ($rows as $row) {
                if (($row['code'] ?? null) === $code && (is_int($row['id'] ?? null) || is_string($row['id'] ?? null))) {
                    $ids[] = $row['id'];
                }
            }

            return $this->deleteRowsByIds($ids);
        });
    }

    /**
     * @param list<int|string> $ids
     */
    private function deleteRowsByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $deleted = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $deleted += (int) $this->connection->executeStatement(
                sprintf('DELETE FROM %s WHERE id IN (%s)', $this->tableName(), $placeholders),
                $chunk,
            );
        }

        return $deleted;
    }

    /**
     * Lightweight menu summary list transferring only the 200-char `_summary` header for modern rows
     * (zero `items_json` and zero `revisions` payload transfer), with transparent fallback for legacy rows.
     *
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function listSummaries(): array
    {
        $rows = $this->runWithSchemaRetry(function (): array {
            $subExpr = $this->connection->getDatabasePlatform()->getSubstringExpression('metadata_json', '1', '200');

            return $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT code, locale, name, max_depth, %s AS meta_head, CASE WHEN metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix THEN items_json ELSE NULL END AS items_json, CASE WHEN (metadata_json IS NULL OR metadata_json NOT LIKE :summary_prefix) AND metadata_json LIKE :draft_needle THEN metadata_json ELSE NULL END AS metadata_json FROM %s ORDER BY code ASC, locale ASC',
                    $subExpr,
                    $this->tableName(),
                ),
                [
                    'summary_prefix' => '{"_summary":%',
                    'draft_needle' => '%"draft"%',
                ],
            );
        });

        $list = [];
        foreach ($rows as $row) {
            $code = is_string($row['code'] ?? null) ? $row['code'] : '';
            if ($code === '') {
                continue;
            }
            $name = is_string($row['name'] ?? null) ? $row['name'] : $code;
            $locale = is_string($row['locale'] ?? null) && $row['locale'] !== '' ? $row['locale'] : null;
            $rawDepth = $row['max_depth'] ?? 4;
            $maxDepth = is_numeric($rawDepth) ? min(10, max(1, (int) $rawDepth)) : 4;

            $fastSummary = self::extractSummaryFromMetaHead(is_string($row['meta_head'] ?? null) ? $row['meta_head'] : null);
            if ($fastSummary !== null) {
                $list[] = [
                    'code' => $code,
                    'name' => $name,
                    'locale' => $locale,
                    'maxDepth' => $maxDepth,
                    'itemCount' => $fastSummary['hasDraft'] ? $fastSummary['draftItemCount'] : $fastSummary['itemCount'],
                    'hasDraft' => $fastSummary['hasDraft'],
                ];
                continue;
            }

            $metaRaw = $row['metadata_json'] ?? null;
            $draftMeta = null;
            if (is_string($metaRaw) && str_contains($metaRaw, '"draft"')) {
                $decodedMeta = json_decode($metaRaw, true, 32);
                if (is_array($decodedMeta) && isset($decodedMeta['draft']) && is_array($decodedMeta['draft'])) {
                    $draftMeta = $decodedMeta['draft'];
                }
            }

            if ($draftMeta !== null && isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
                $itemCount = $draftMeta['itemCount'];
            } elseif ($draftMeta !== null && isset($draftMeta['items']) && is_array($draftMeta['items'])) {
                $itemCount = self::countRawArrayNodes($draftMeta['items']);
            } else {
                $rawItemsJson = $row['items_json'] ?? null;
                if (!is_string($rawItemsJson) || $rawItemsJson === '' || $rawItemsJson === '[]') {
                    $itemCount = 0;
                } else {
                    $decodedItems = json_decode($rawItemsJson, true, 32);
                    $itemCount = is_array($decodedItems) ? self::countRawArrayNodes($decodedItems) : 0;
                }
            }

            $list[] = [
                'code' => $code,
                'name' => $name,
                'locale' => $locale,
                'maxDepth' => $maxDepth,
                'itemCount' => $itemCount,
                'hasDraft' => $draftMeta !== null,
            ];
        }

        return $list;
    }

    /**
     * Prepends a fixed pure-ASCII `_summary` header and places historical `revisions` last
     * so `listSummaries()` can project `SUBSTR(metadata_json, 1, 200)` with zero `items_json`
     * or `revisions` payload transfer.
     */
    private function encodeMetadataJson(MenuDefinition $menu, int $jsonFlags): string
    {
        $publishedCount = self::countMenuNodes($menu->items);
        $draftMeta = isset($menu->metadata['draft']) && is_array($menu->metadata['draft']) ? $menu->metadata['draft'] : null;
        $draftCount = 0;
        if ($draftMeta !== null) {
            if (isset($draftMeta['itemCount']) && is_int($draftMeta['itemCount'])) {
                $draftCount = max(0, $draftMeta['itemCount']);
            } elseif (isset($draftMeta['items']) && is_array($draftMeta['items'])) {
                $draftCount = self::countRawArrayNodes($draftMeta['items']);
            }
        }

        $orderedMeta = [
            '_summary' => [
                'itemCount' => $publishedCount,
                'hasDraft' => $draftMeta !== null,
                'draftItemCount' => $draftCount,
                'neverPublished' => ($menu->metadata['neverPublished'] ?? false) === true,
            ],
        ];
        foreach ($menu->metadata as $metaKey => $metaVal) {
            if ($metaKey === '_summary' || $metaKey === 'revisions') {
                continue;
            }
            $orderedMeta[$metaKey] = $metaVal;
        }
        if (array_key_exists('revisions', $menu->metadata)) {
            $orderedMeta['revisions'] = $menu->metadata['revisions'];
        }

        return json_encode($orderedMeta, $jsonFlags | \JSON_THROW_ON_ERROR);
    }

    /**
     * Parses the leading pure-ASCII `_summary` object from a 200-char `SUBSTR(metadata_json, 1, 200)` projection.
     *
     * @return array{itemCount: int, hasDraft: bool, draftItemCount: int, neverPublished: bool}|null
     */
    private static function extractSummaryFromMetaHead(?string $metaHead): ?array
    {
        if ($metaHead === null || !str_starts_with($metaHead, '{"_summary":{')) {
            return null;
        }

        $closePos = strpos($metaHead, '}', 13);
        if ($closePos === false) {
            return null;
        }

        $summaryJson = substr($metaHead, 12, $closePos - 11);
        $decoded = json_decode($summaryJson, true, 4);
        if (
            !is_array($decoded)
            || !isset($decoded['itemCount'], $decoded['hasDraft'], $decoded['draftItemCount'])
            || !is_int($decoded['itemCount'])
            || !is_bool($decoded['hasDraft'])
            || !is_int($decoded['draftItemCount'])
        ) {
            return null;
        }

        return [
            'itemCount' => max(0, $decoded['itemCount']),
            'hasDraft' => $decoded['hasDraft'],
            'draftItemCount' => max(0, $decoded['draftItemCount']),
            'neverPublished' => ($decoded['neverPublished'] ?? false) === true,
        ];
    }

    /**
     * @param list<\LiveUX\MenuBuilderBundle\Model\MenuItemNode> $nodes
     */
    private static function countMenuNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            ++$count;
            if ($node->children !== []) {
                $count += self::countMenuNodes($node->children);
            }
        }

        return $count;
    }

    /**
     * @param array<mixed, mixed> $items
     */
    private static function countRawArrayNodes(array $items, int $depth = 1): int
    {
        if ($depth > 12) {
            return 0;
        }

        $count = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            ++$count;
            if (isset($item['children']) && is_array($item['children']) && $item['children'] !== []) {
                $count += self::countRawArrayNodes($item['children'], $depth + 1);
            }
        }

        return $count;
    }

    /**
     * Lightweight stored menu row count without hydrating JSON payloads.
     */
    public function countAll(): int
    {
        $raw = $this->runWithSchemaRetry(
            fn (): mixed => $this->connection->fetchOne(
                sprintf('SELECT COUNT(*) FROM %s', $this->tableName()),
            ),
        );

        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Executes a DB operation directly (zero extra information_schema queries on warm DBs)
     * and lazily creates the table once if TableNotFoundException is thrown.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function runWithSchemaRetry(callable $operation): mixed
    {
        if ($this->schemaEnsured || !$this->autoCreateTables) {
            return $operation();
        }

        $useSavepoint = $this->connection->isTransactionActive()
            && $this->connection->getDatabasePlatform()->supportsSavepoints();
        $savepoint = 'liveux_mb_sch_' . bin2hex(random_bytes(4));
        if ($useSavepoint) {
            $this->connection->createSavepoint($savepoint);
        }

        try {
            $result = $operation();
        } catch (TableNotFoundException) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }

            $this->ensureSchema();

            return $operation();
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }

            throw $e;
        }

        if ($useSavepoint) {
            $this->releaseSavepointSafely($savepoint);
        }
        if (!$this->connection->isTransactionActive()) {
            $this->schemaEnsured = true;
        }

        return $result;
    }

    private function ensureSchema(): void
    {
        if ($this->schemaEnsured || !$this->autoCreateTables) {
            return;
        }

        $schemaManager = $this->connection->createSchemaManager();
        if ($schemaManager->tablesExist([$this->tableName()])) {
            if (!$this->connection->isTransactionActive()) {
                $this->schemaEnsured = true;
            }

            return;
        }

        $platform = $this->connection->getDatabasePlatform();
        $ddlStatements = $this->buildCreateTableSql($platform);

        // MySQL/MariaDB and Oracle implicitly commit on DDL, destroying savepoints while DBAL still tracks an active transaction.
        $supportsTransactionalDdl = !($platform instanceof AbstractMySQLPlatform || $platform instanceof OraclePlatform);
        $inTransactionalDdl = $supportsTransactionalDdl && $this->connection->isTransactionActive();
        $useSavepoint = $inTransactionalDdl && $platform->supportsSavepoints();
        $savepoint = 'liveux_mb_ddl_' . bin2hex(random_bytes(4));
        if ($useSavepoint) {
            $this->connection->createSavepoint($savepoint);
        }

        try {
            foreach ($ddlStatements as $sql) {
                $this->connection->executeStatement($sql);
            }
            if ($useSavepoint) {
                $this->releaseSavepointSafely($savepoint);
            }
        } catch (TableExistsException) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }
            // Another concurrent request created the table first.
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }

            throw $e;
        }

        // Only cache schemaEnsured when DDL cannot be rolled back by an outer transaction.
        if (!$inTransactionalDdl) {
            $this->schemaEnsured = true;
        }
    }

    /**
     * Uses DBAL 4.3+/4.5+ TableEditor APIs when available to avoid runtime deprecations,
     * falling back to Schema::createTable() on DBAL 3.9–4.2.
     *
     * @return list<string>
     */
    private function buildCreateTableSql(AbstractPlatform $platform): array
    {
        $tableName = $this->tableName();
        $uniqueName = 'uniq_' . $tableName . '_code_locale';
        $localeNameIdx = 'idx_' . $tableName . '_locale_name';

        if (
            class_exists(TableEditor::class)
            && class_exists(IndexType::class)
            // @phpstan-ignore function.alreadyNarrowedType
            && method_exists(ColumnEditor::class, 'setTypeName')
            // @phpstan-ignore function.alreadyNarrowedType
            && method_exists(IndexEditor::class, 'setUnquotedColumnNames')
            // @phpstan-ignore function.alreadyNarrowedType
            && method_exists(PrimaryKeyConstraintEditor::class, 'setUnquotedColumnNames')
        ) {
            $table = Table::editor()
                ->setUnquotedName($tableName)
                ->setColumns(
                    Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                    Column::editor()->setUnquotedName('code')->setTypeName(Types::STRING)->setLength(120)->create(),
                    Column::editor()->setUnquotedName('locale')->setTypeName(Types::STRING)->setLength(16)->setDefaultValue('')->create(),
                    Column::editor()->setUnquotedName('name')->setTypeName(Types::STRING)->setLength(180)->create(),
                    Column::editor()->setUnquotedName('max_depth')->setTypeName(Types::INTEGER)->setDefaultValue(4)->create(),
                    Column::editor()->setUnquotedName('items_json')->setTypeName(Types::TEXT)->setLength(16777215)->create(),
                    Column::editor()->setUnquotedName('metadata_json')->setTypeName(Types::TEXT)->setLength(16777215)->setNotNull(false)->create(),
                    Column::editor()->setUnquotedName('updated_at')->setTypeName(Types::STRING)->setLength(32)->create(),
                )
                ->setPrimaryKeyConstraint(
                    PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create(),
                )
                ->addIndex(
                    Index::editor()
                        ->setUnquotedName($uniqueName)
                        ->setUnquotedColumnNames('code', 'locale')
                        ->setType(IndexType::UNIQUE)
                        ->create(),
                )
                ->addIndex(
                    Index::editor()
                        ->setUnquotedName($localeNameIdx)
                        ->setUnquotedColumnNames('locale', 'name')
                        ->setType(IndexType::REGULAR)
                        ->create(),
                )
                ->create();

            return $platform->getCreateTableSQL($table);
        }

        $schema = new Schema();
        $table = $schema->createTable($tableName);
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('code', 'string', ['length' => 120]);
        $table->addColumn('locale', 'string', ['length' => 16, 'default' => '']);
        $table->addColumn('name', 'string', ['length' => 180]);
        $table->addColumn('max_depth', 'integer', ['default' => 4]);
        $table->addColumn('items_json', 'text', ['length' => 16777215]);
        $table->addColumn('metadata_json', 'text', ['length' => 16777215, 'notnull' => false]);
        $table->addColumn('updated_at', 'string', ['length' => 32]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['code', 'locale'], $uniqueName);
        $table->addIndex(['locale', 'name'], $localeNameIdx);

        return $schema->toSql($platform);
    }

    /**
     * Case-sensitive upsert that avoids aborted-transaction (PostgreSQL 25P02) crashes,
     * prevents silent cross-case overwrites on case-insensitive MySQL/SQL Server collations,
     * and protects concurrent INSERT races inside active transactions with a SAVEPOINT.
     *
     * @param array<string, mixed> $rowPayload
     */
    private function upsertRow(string $code, string $localeKey, array $rowPayload): void
    {
        if ($this->tryUpdateExistingRow($code, $localeKey, $rowPayload, false)) {
            return;
        }

        $useSavepoint = $this->connection->isTransactionActive()
            && $this->connection->getDatabasePlatform()->supportsSavepoints();
        $savepoint = 'liveux_mb_ins_' . bin2hex(random_bytes(4));
        if ($useSavepoint) {
            $this->connection->createSavepoint($savepoint);
        }

        try {
            $this->connection->insert($this->tableName(), array_merge([
                'code' => $code,
                'locale' => $localeKey,
            ], $rowPayload));

            if ($useSavepoint) {
                $this->releaseSavepointSafely($savepoint);
            }
        } catch (UniqueConstraintViolationException) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }

            if ($this->tryUpdateExistingRow($code, $localeKey, $rowPayload, true)) {
                return;
            }

            // Rival transaction rolled back or deleted the row before our UPDATE; retry once under a savepoint.
            $retrySavepoint = 'liveux_mb_ins2_' . bin2hex(random_bytes(4));
            $createdRetrySavepoint = $useSavepoint && $this->connection->isTransactionActive();
            if ($createdRetrySavepoint) {
                $this->connection->createSavepoint($retrySavepoint);
            }
            try {
                $this->connection->insert($this->tableName(), array_merge([
                    'code' => $code,
                    'locale' => $localeKey,
                ], $rowPayload));
                if ($createdRetrySavepoint) {
                    $this->releaseSavepointSafely($retrySavepoint);
                }
            } catch (UniqueConstraintViolationException $retryConflict) {
                if ($createdRetrySavepoint && $this->connection->isTransactionActive()) {
                    $this->rollbackAndReleaseSavepoint($retrySavepoint);
                }
                if (!$this->tryUpdateExistingRow($code, $localeKey, $rowPayload, true)) {
                    throw $retryConflict;
                }
            } catch (\Throwable $retryError) {
                if ($createdRetrySavepoint && $this->connection->isTransactionActive()) {
                    $this->rollbackAndReleaseSavepoint($retrySavepoint);
                }

                throw $retryError;
            }
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->rollbackAndReleaseSavepoint($savepoint);
            }

            throw $e;
        }
    }

    /**
     * Attempts to update an existing exact-case row by primary key, re-verifying with a locking read
     * if 0 rows were affected so neither InnoDB REPEATABLE READ stale snapshots nor concurrent
     * delete+re-insert ID replacements can silently drop a write.
     *
     * @param array<string, mixed> $rowPayload
     */
    private function tryUpdateExistingRow(string $code, string $localeKey, array $rowPayload, bool $initialLockingRead = false): bool
    {
        $targetId = $this->findExactRowIdOrRejectCaseCollision($code, $localeKey, lockingRead: $initialLockingRead);
        for ($attempt = 0; $attempt < 3 && $targetId !== null; ++$attempt) {
            $updated = (int) $this->connection->update($this->tableName(), $rowPayload, ['id' => $targetId]);
            if ($updated > 0) {
                return true;
            }
            $recheckId = $this->findExactRowIdOrRejectCaseCollision($code, $localeKey, lockingRead: true);
            if ($recheckId !== null && (string) $recheckId === (string) $targetId) {
                return true;
            }
            $targetId = $recheckId;
        }

        return false;
    }

    /**
     * Resolves the primary key for an exact case-sensitive (code, locale) row, or throws
     * InvalidMenuTreeException if a case-insensitive SQL collation matched a different-case menu.
     *
     * When $lockingRead is true inside a MySQL/MariaDB transaction, appends FOR UPDATE so InnoDB
     * performs a current read instead of a stale REPEATABLE READ MVCC snapshot read.
     */
    private function findExactRowIdOrRejectCaseCollision(string $code, string $localeKey, bool $lockingRead = false): int|string|null
    {
        $sql = sprintf('SELECT id, code, locale FROM %s WHERE code = :code AND locale = :locale', $this->tableName());
        if (
            $lockingRead
            && $this->connection->isTransactionActive()
            && $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
        ) {
            $sql .= ' FOR UPDATE';
        }

        $rows = $this->connection->fetchAllAssociative(
            $sql,
            ['code' => $code, 'locale' => $localeKey],
        );

        foreach ($rows as $row) {
            if (($row['code'] ?? null) === $code && $this->normalizeRowLocale($row) === $localeKey && (is_int($row['id'] ?? null) || is_string($row['id'] ?? null))) {
                return $row['id'];
            }
        }

        if ($rows !== []) {
            throw new InvalidMenuTreeException(sprintf('Menu "%s" collides with an existing record that differs only by letter case in this database collation.', $code));
        }

        return null;
    }

    /**
     * Normalizes nullable DB locale values so Oracle (which treats '' as NULL) matches global menus safely.
     *
     * @param array<string, mixed> $row
     */
    private function normalizeRowLocale(array $row): string
    {
        $raw = $row['locale'] ?? null;

        return is_string($raw) ? $raw : '';
    }

    private function sanitizeStoredName(string $name): string
    {
        $utf8Clean = preg_match('//u', $name) === 1 ? $name : mb_scrub($name, 'UTF-8');
        $cleaned = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8Clean) ?? $utf8Clean);

        return mb_substr($cleaned, 0, 180, 'UTF-8');
    }

    private function jsonEncodeFlags(): int
    {
        // SQL Server maps Types::TEXT to non-Unicode VARCHAR(MAX); use lossless ASCII \uXXXX escapes there.
        if ($this->connection->getDatabasePlatform() instanceof SQLServerPlatform) {
            return \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;
        }

        return \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;
    }

    private function releaseSavepointSafely(string $savepoint): void
    {
        try {
            $this->connection->releaseSavepoint($savepoint);
        } catch (\Throwable) {
            // Non-transactional DDL platforms (MySQL/MariaDB, Oracle) may have implicitly committed
            // the outer transaction earlier, invalidating savepoints while DBAL still tracks nesting.
        }
    }

    private function rollbackAndReleaseSavepoint(string $savepoint): void
    {
        try {
            $this->connection->rollbackSavepoint($savepoint);
        } catch (\Throwable) {
            return;
        }

        $this->releaseSavepointSafely($savepoint);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): MenuDefinition
    {
        $rawItemsJson = $row['items_json'] ?? null;
        $decodedItems = is_string($rawItemsJson) && $rawItemsJson !== '' && $rawItemsJson !== '[]'
            ? json_decode($rawItemsJson, true, 32)
            : [];
        $rawMetaJson = $row['metadata_json'] ?? null;
        $decodedMeta = is_string($rawMetaJson) && $rawMetaJson !== '' && $rawMetaJson !== '{}' && $rawMetaJson !== '[]'
            ? json_decode($rawMetaJson, true, 32)
            : [];
        $localeVal = is_string($row['locale'] ?? null) && $row['locale'] !== '' ? $row['locale'] : null;

        $items = [];
        if ($decodedItems !== [] && is_array($decodedItems)) {
            try {
                $items = $this->serializer->denormalizeItems(array_values($decodedItems));
            } catch (InvalidMenuTreeException) {
                $items = [];
            }
        }

        $metadata = [];
        if (is_array($decodedMeta)) {
            foreach ($decodedMeta as $metaKey => $metaVal) {
                if (is_string($metaKey) && $metaKey !== '_summary') {
                    $metadata[$metaKey] = $metaVal;
                }
            }
        }

        $updatedAt = null;
        if (isset($row['updated_at']) && is_string($row['updated_at'])) {
            try {
                $updatedAt = new \DateTimeImmutable($row['updated_at']);
            } catch (\Exception) {
                $updatedAt = null;
            }
        }

        return new MenuDefinition(
            code: is_string($row['code'] ?? null) ? $row['code'] : '',
            name: is_string($row['name'] ?? null) ? $row['name'] : '',
            items: $items,
            maxDepth: is_numeric($row['max_depth'] ?? null) ? min(10, max(1, (int) $row['max_depth'])) : 4,
            locale: $localeVal,
            metadata: $metadata,
            updatedAt: $updatedAt,
        );
    }
}
