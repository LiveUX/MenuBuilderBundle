<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;

final class DoctrineDbalMenuStorage implements MenuStorageInterface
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

    public function find(string $code, ?string $locale = null): ?MenuDefinition
    {
        $row = $this->runWithSchemaRetry(
            fn (): array|false => $this->connection->fetchAssociative(
                sprintf('SELECT * FROM %s WHERE code = :code AND locale = :locale', $this->tableName()),
                ['code' => $code, 'locale' => $locale ?? ''],
            ),
        );

        if ($row === false) {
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

            return $this->connection->fetchAllAssociative(
                sprintf('SELECT * FROM %s WHERE locale = :locale ORDER BY name ASC', $this->tableName()),
                ['locale' => $locale],
            );
        });

        return array_map(fn (array $row): MenuDefinition => $this->hydrateRow($row), $rows);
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

        $menus = [];
        foreach ($rows as $row) {
            $definition = $this->hydrateRow($row);
            $menus[$definition->locale ?? ''] = $definition;
        }

        return $menus;
    }

    public function save(MenuDefinition $menu): void
    {
        $now = ($menu->updatedAt ?? new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        $localeKey = $menu->locale ?? '';
        $itemsJson = json_encode($this->serializer->normalizeItems($menu->items), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $metaJson = json_encode($menu->metadata, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $rowPayload = [
            'name' => mb_substr($menu->name, 0, 180, 'UTF-8'),
            'max_depth' => $menu->maxDepth,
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
        $itemsJson = json_encode($this->serializer->normalizeItems($menu->items), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $metaJson = json_encode($menu->metadata, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $rowPayload = [
            'name' => mb_substr($menu->name, 0, 180, 'UTF-8'),
            'max_depth' => $menu->maxDepth,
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
                    $this->connection->releaseSavepoint($savepoint);
                }

                return true;
            } catch (UniqueConstraintViolationException) {
                if ($useSavepoint && $this->connection->isTransactionActive()) {
                    $this->connection->rollbackSavepoint($savepoint);
                }

                return false;
            } catch (\Throwable $e) {
                if ($useSavepoint && $this->connection->isTransactionActive()) {
                    $this->connection->rollbackSavepoint($savepoint);
                }

                throw $e;
            }
        });
    }

    public function delete(string $code, ?string $locale = null): void
    {
        $this->runWithSchemaRetry(function () use ($code, $locale): void {
            $this->connection->delete($this->tableName(), [
                'code' => $code,
                'locale' => $locale ?? '',
            ]);
        });
    }

    public function tableName(): string
    {
        return $this->tablePrefix . 'menus';
    }

    /**
     * Lightweight distinct code listing (zero JSON decoding / object hydration) for cache invalidation.
     *
     * @return list<string>
     */
    public function findAllCodes(): array
    {
        $rows = $this->runWithSchemaRetry(
            fn (): array => $this->connection->fetchFirstColumn(
                sprintf('SELECT DISTINCT code FROM %s', $this->tableName()),
            ),
        );

        $codes = [];
        foreach ($rows as $code) {
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Lightweight existence check across all locales for a menu code without hydrating JSON.
     */
    public function hasCode(string $code): bool
    {
        $found = $this->runWithSchemaRetry(
            fn (): mixed => $this->connection->fetchOne(
                sprintf('SELECT 1 FROM %s WHERE code = :code LIMIT 1', $this->tableName()),
                ['code' => $code],
            ),
        );

        return $found !== false && $found !== null;
    }

    /**
     * Deletes all locale variants for a menu code in a single indexed SQL query.
     */
    public function deleteByCode(string $code): int
    {
        return $this->runWithSchemaRetry(
            fn (): int => (int) $this->connection->delete($this->tableName(), ['code' => $code]),
        );
    }

    /**
     * Lightweight menu summary list avoiding MenuItemNode object hydration and skipping
     * metadata_json decoding when no server draft is present.
     *
     * @return list<array{code: string, name: string, locale: ?string, maxDepth: int, itemCount: int, hasDraft: bool}>
     */
    public function listSummaries(): array
    {
        $rows = $this->runWithSchemaRetry(
            fn (): array => $this->connection->fetchAllAssociative(
                sprintf('SELECT code, locale, name, max_depth, items_json, metadata_json FROM %s ORDER BY code ASC, locale ASC', $this->tableName()),
            ),
        );

        $list = [];
        foreach ($rows as $row) {
            $code = is_string($row['code'] ?? null) ? $row['code'] : '';
            if ($code === '') {
                continue;
            }
            $name = is_string($row['name'] ?? null) ? $row['name'] : $code;
            $locale = is_string($row['locale'] ?? null) && $row['locale'] !== '' ? $row['locale'] : null;
            $rawDepth = $row['max_depth'] ?? 4;
            $maxDepth = is_numeric($rawDepth) ? (int) $rawDepth : 4;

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
                $decodedItems = is_string($row['items_json'] ?? null) ? json_decode($row['items_json'], true, 32) : [];
                $itemCount = is_array($decodedItems) ? self::countRawArrayNodes($decodedItems) : 0;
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
                $this->connection->rollbackSavepoint($savepoint);
            }

            $this->ensureSchema();

            return $operation();
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->connection->rollbackSavepoint($savepoint);
            }

            throw $e;
        }

        if ($useSavepoint) {
            $this->connection->releaseSavepoint($savepoint);
        }
        $this->schemaEnsured = true;

        return $result;
    }

    private function ensureSchema(): void
    {
        if ($this->schemaEnsured || !$this->autoCreateTables) {
            return;
        }

        $schemaManager = $this->connection->createSchemaManager();
        if ($schemaManager->tablesExist([$this->tableName()])) {
            $this->schemaEnsured = true;

            return;
        }

        $schema = new Schema();
        $table = $schema->createTable($this->tableName());
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('code', 'string', ['length' => 120]);
        $table->addColumn('locale', 'string', ['length' => 16, 'default' => '']);
        $table->addColumn('name', 'string', ['length' => 180]);
        $table->addColumn('max_depth', 'integer', ['default' => 4]);
        $table->addColumn('items_json', 'text', ['length' => 16777215]);
        $table->addColumn('metadata_json', 'text', ['length' => 16777215, 'notnull' => false]);
        $table->addColumn('updated_at', 'string', ['length' => 32]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['code', 'locale'], 'uniq_' . $this->tableName() . '_code_locale');

        $useSavepoint = $this->connection->isTransactionActive()
            && $this->connection->getDatabasePlatform()->supportsSavepoints();
        $savepoint = 'liveux_mb_ddl_' . bin2hex(random_bytes(4));
        if ($useSavepoint) {
            $this->connection->createSavepoint($savepoint);
        }

        try {
            foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
                $this->connection->executeStatement($sql);
            }
            if ($useSavepoint) {
                $this->connection->releaseSavepoint($savepoint);
            }
        } catch (TableExistsException) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->connection->rollbackSavepoint($savepoint);
            }
            // Another concurrent request created the table first.
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->connection->rollbackSavepoint($savepoint);
            }

            throw $e;
        }

        $this->schemaEnsured = true;
    }

    /**
     * UPDATE-first upsert that avoids aborted-transaction (PostgreSQL 25P02) crashes:
     * uses 1 SQL query on existing rows, checks existence when 0 rows affected (MySQL identical values),
     * and protects concurrent INSERT races inside active transactions with a SAVEPOINT.
     *
     * @param array<string, mixed> $rowPayload
     */
    private function upsertRow(string $code, string $localeKey, array $rowPayload): void
    {
        $updated = $this->connection->update($this->tableName(), $rowPayload, [
            'code' => $code,
            'locale' => $localeKey,
        ]);

        if ((int) $updated > 0) {
            return;
        }

        $existing = $this->connection->fetchOne(
            sprintf('SELECT id FROM %s WHERE code = :code AND locale = :locale', $this->tableName()),
            ['code' => $code, 'locale' => $localeKey],
        );

        if ($existing !== false) {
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
                $this->connection->releaseSavepoint($savepoint);
            }
        } catch (UniqueConstraintViolationException) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->connection->rollbackSavepoint($savepoint);
            }

            $this->connection->update($this->tableName(), $rowPayload, [
                'code' => $code,
                'locale' => $localeKey,
            ]);
        } catch (\Throwable $e) {
            if ($useSavepoint && $this->connection->isTransactionActive()) {
                $this->connection->rollbackSavepoint($savepoint);
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRow(array $row): MenuDefinition
    {
        $decodedItems = is_string($row['items_json'] ?? null) ? json_decode($row['items_json'], true, 32) : [];
        $decodedMeta = is_string($row['metadata_json'] ?? null) ? json_decode($row['metadata_json'], true, 32) : [];
        $localeVal = is_string($row['locale'] ?? null) && $row['locale'] !== '' ? $row['locale'] : null;

        $items = [];
        if (is_array($decodedItems)) {
            try {
                $items = $this->serializer->denormalizeItems(array_values($decodedItems));
            } catch (InvalidMenuTreeException) {
                $items = [];
            }
        }

        $metadata = [];
        if (is_array($decodedMeta)) {
            foreach ($decodedMeta as $metaKey => $metaVal) {
                if (is_string($metaKey)) {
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
            maxDepth: is_numeric($row['max_depth'] ?? null) ? (int) $row['max_depth'] : 4,
            locale: $localeVal,
            metadata: $metadata,
            updatedAt: $updatedAt,
        );
    }
}
