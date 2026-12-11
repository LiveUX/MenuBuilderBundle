<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Source;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use LiveUX\MenuBuilderBundle\Contract\BatchResolvableMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;

/**
 * Ready-to-use base class for Doctrine ORM entity menu sources.
 * Uses limit + 1 fetching for fast pagination and IN(:ids) batch resolution
 * while respecting createBaseQueryBuilder() visibility constraints (e.g. active/published only).
 */
abstract class AbstractDoctrineMenuSource implements BatchResolvableMenuSourceInterface
{
    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isSearchable(): bool
    {
        return true;
    }

    public function getBadgeColor(): string
    {
        return '#4f46e5';
    }

    public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
    {
        $safePage = min(1000, max(1, $page));
        $safeLimit = min(100, max(1, $limit));
        $offset = ($safePage - 1) * $safeLimit;

        $qb = $this->createBaseQueryBuilder('e');
        $trimmedQuery = trim($query);
        if ($trimmedQuery !== '') {
            $this->applySearchFilter($qb, 'e', $trimmedQuery);
        }

        $countQb = $safePage === 1 ? clone $qb : null;

        $qb->setFirstResult($offset)
            ->setMaxResults($safeLimit + 1);

        /** @var list<object> $entities */
        $entities = $qb->getQuery()->getResult();
        $hasMore = count($entities) > $safeLimit;
        if ($hasMore) {
            array_pop($entities);
        }

        $items = array_map(fn (object $entity): MenuSourceItem => $this->mapEntityToItem($entity), $entities);
        $total = null;
        if ($countQb !== null) {
            $total = $hasMore
                ? $this->countMatchingEntities($countQb, 'e')
                : count($items);
        }

        return new MenuSourceResult(
            items: $items,
            page: $safePage,
            limit: $safeLimit,
            hasMore: $hasMore,
            total: $total,
        );
    }

    public function resolveItem(string $entityId): ?MenuSourceItem
    {
        $resolved = $this->resolveItems([$entityId]);

        return $resolved[$entityId] ?? null;
    }

    /**
     * Resolves multiple entity IDs in bounded SQL batches while honoring createBaseQueryBuilder()
     * active/published filters and skipping type-incompatible IDs (PostgreSQL safety).
     *
     * @param list<string> $entityIds
     *
     * @return array<int|string, MenuSourceItem>
     */
    public function resolveItems(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }

        $idField = $this->getIdentifierField();
        $normalizedIds = $this->normalizeIdentifierValues($idField, array_values(array_unique($entityIds)));
        if ($normalizedIds === []) {
            return [];
        }

        $resolved = [];
        foreach (array_chunk($normalizedIds, 200) as $chunk) {
            $qb = $this->createBaseQueryBuilder('e')
                ->resetDQLPart('orderBy')
                ->andWhere(sprintf('e.%s IN (:liveux_ids)', $idField))
                ->setParameter('liveux_ids', $chunk);

            /** @var list<object> $entities */
            $entities = $qb->getQuery()->getResult();

            foreach ($entities as $entity) {
                $item = $this->mapEntityToItem($entity);
                $resolved[$item->entityId] = $item;
            }
        }

        return $resolved;
    }

    /**
     * @return class-string<object>
     */
    abstract protected function getEntityClass(): string;

    abstract protected function applySearchFilter(QueryBuilder $qb, string $alias, string $query): void;

    abstract protected function mapEntityToItem(object $entity): MenuSourceItem;

    protected function getIdentifierField(): string
    {
        return 'id';
    }

    /**
     * Computes exact distinct entity count on page 1 when more records exist.
     * Override to return null on multi-million row tables where exact COUNT is undesired.
     */
    protected function countMatchingEntities(QueryBuilder $qb, string $alias): ?int
    {
        try {
            $countQb = clone $qb;
            $countQb->resetDQLPart('orderBy')
                ->setFirstResult(null)
                ->setMaxResults(null)
                ->select(sprintf('COUNT(DISTINCT %s.%s)', $alias, $this->getIdentifierField()));

            return (int) $countQb->getQuery()->getSingleScalarResult();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function escapeLike(string $query): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query, 'UTF-8'));
    }

    /**
     * Filters and casts entity IDs according to Doctrine field metadata so invalid strings
     * cannot trigger PostgreSQL InvalidTextRepresentation errors on integer/UUID columns.
     *
     * @param list<string> $entityIds
     *
     * @return list<int|string>
     */
    private function normalizeIdentifierValues(string $idField, array $entityIds): array
    {
        $fieldType = null;
        try {
            $metadata = $this->entityManager->getClassMetadata($this->getEntityClass());
            if ($metadata->hasField($idField)) {
                $fieldType = $metadata->getTypeOfField($idField);
            }
        } catch (\Throwable) {
            $fieldType = null;
        }

        if ($fieldType === 'smallint' || $fieldType === 'integer') {
            $min = $fieldType === 'smallint' ? -32768 : -2147483648;
            $max = $fieldType === 'smallint' ? 32767 : 2147483647;
            $normalized = [];
            foreach ($entityIds as $id) {
                if (preg_match('/^-?\d{1,10}\z/', $id) !== 1) {
                    continue;
                }
                $intVal = (int) $id;
                if ($intVal >= $min && $intVal <= $max) {
                    $normalized[] = $intVal;
                }
            }

            return $normalized;
        }

        if ($fieldType === 'bigint') {
            return array_values(array_filter(
                $entityIds,
                self::isValidSignedBigInt(...),
            ));
        }

        if ($fieldType === 'guid' || $fieldType === 'uuid') {
            return array_values(array_filter(
                $entityIds,
                static fn (string $id): bool => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id) === 1,
            ));
        }

        return $entityIds;
    }

    private static function isValidSignedBigInt(string $id): bool
    {
        if (preg_match('/^-?\d{1,19}\z/', $id) !== 1) {
            return false;
        }

        $isNegative = str_starts_with($id, '-');
        $digits = ltrim($isNegative ? substr($id, 1) : $id, '0');
        if ($digits === '' || strlen($digits) < 19) {
            return true;
        }

        return strcmp($digits, $isNegative ? '9223372036854775808' : '9223372036854775807') <= 0;
    }

    protected function createBaseQueryBuilder(string $alias): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select($alias)
            ->from($this->getEntityClass(), $alias);
    }
}
