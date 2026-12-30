<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Source;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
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
    /** @var array<string, string|null> */
    private array $identifierFieldTypeCache = [];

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
        $utf8Query = preg_match('//u', $query) === 1 ? $query : mb_scrub($query, 'UTF-8');
        $cleanQuery = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $utf8Query) ?? $utf8Query;
        $trimmedQuery = mb_substr(trim($cleanQuery), 0, 120, 'UTF-8');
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

        $idField = $this->resolveSafeIdentifierField();
        $fieldType = $this->resolveIdentifierFieldType($idField);
        $prepared = $this->prepareIdentifierBatch($fieldType, array_values(array_unique($entityIds)));
        if ($prepared['values'] === []) {
            return [];
        }

        $paramType = $prepared['paramType'];
        $canonicalToRequested = $prepared['canonicalToRequested'];

        $resolved = [];
        foreach (array_chunk($prepared['values'], 200) as $chunk) {
            $qb = $this->createBaseQueryBuilder('e')
                ->resetDQLPart('orderBy')
                ->andWhere(sprintf('e.%s IN (:liveux_ids)', $idField));
            if ($paramType !== null) {
                $qb->setParameter('liveux_ids', $chunk, $paramType);
            } else {
                $qb->setParameter('liveux_ids', $chunk);
            }

            /** @var list<object> $entities */
            $entities = $qb->getQuery()->getResult();

            foreach ($entities as $entity) {
                $item = $this->mapEntityToItem($entity);
                $resolved[$item->entityId] = $item;
                $canonicalKey = $this->canonicalizeIdentifierKey($fieldType, $item->entityId);
                if (isset($canonicalToRequested[$canonicalKey])) {
                    foreach ($canonicalToRequested[$canonicalKey] as $requestedId) {
                        $resolved[$requestedId] = $item;
                    }
                }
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
                ->select(sprintf('COUNT(DISTINCT %s.%s)', $alias, $this->resolveSafeIdentifierField()));

            return (int) $countQb->getQuery()->getSingleScalarResult();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function escapeLike(string $query): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query, 'UTF-8'));
    }

    private function resolveSafeIdentifierField(): string
    {
        $idField = trim($this->getIdentifierField());
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', $idField) !== 1) {
            throw new \LogicException(sprintf('Invalid Doctrine identifier field "%s" in %s.', $idField, static::class));
        }

        return $idField;
    }

    private function resolveIdentifierFieldType(string $idField): ?string
    {
        if (array_key_exists($idField, $this->identifierFieldTypeCache)) {
            return $this->identifierFieldTypeCache[$idField];
        }

        try {
            $metadata = $this->entityManager->getClassMetadata($this->getEntityClass());
            if ($metadata->hasField($idField)) {
                return $this->identifierFieldTypeCache[$idField] = $metadata->getTypeOfField($idField);
            }
        } catch (\Throwable) {
        }

        return $this->identifierFieldTypeCache[$idField] = null;
    }

    private function canonicalizeIdentifierKey(?string $fieldType, string $id): string
    {
        if ($fieldType === 'smallint' || $fieldType === 'integer') {
            return (string) (int) $id;
        }
        if ($fieldType === 'bigint') {
            $neg = str_starts_with($id, '-');
            $digits = ltrim($neg ? substr($id, 1) : $id, '0');

            return $digits === '' ? '0' : ($neg ? '-' . $digits : $digits);
        }
        if ($fieldType === 'guid' || $fieldType === 'uuid' || $fieldType === 'uuid_binary' || $fieldType === 'uuid_binary_ordered_time') {
            return strtolower($id);
        }
        if ($fieldType === 'ulid') {
            return strtoupper($id);
        }

        return $id;
    }

    /**
     * Filters, converts (including binary DBAL uuid/ulid types), and maps non-canonical requested IDs
     * so invalid strings never trigger PostgreSQL errors and non-canonical IDs never cause false pruning.
     *
     * @param list<string> $entityIds
     *
     * @return array{values: list<mixed>, paramType: ArrayParameterType|int|null, canonicalToRequested: array<int|string, list<string>>}
     */
    private function prepareIdentifierBatch(?string $fieldType, array $entityIds): array
    {
        $canonicalToRequested = [];
        $paramType = null;

        if ($fieldType === 'smallint' || $fieldType === 'integer') {
            $min = $fieldType === 'smallint' ? -32768 : -2147483648;
            $max = $fieldType === 'smallint' ? 32767 : 2147483647;
            $values = [];
            foreach ($entityIds as $id) {
                if (preg_match('/^-?\d{1,10}\z/', $id) !== 1) {
                    continue;
                }
                $intVal = (int) $id;
                if ($intVal >= $min && $intVal <= $max) {
                    $canonicalKey = (string) $intVal;
                    if (!isset($canonicalToRequested[$canonicalKey])) {
                        $values[] = $intVal;
                    }
                    $canonicalToRequested[$canonicalKey][] = $id;
                }
            }

            return ['values' => $values, 'paramType' => null, 'canonicalToRequested' => $canonicalToRequested];
        }

        if ($fieldType === 'bigint') {
            $values = [];
            foreach ($entityIds as $id) {
                if (!self::isValidSignedBigInt($id)) {
                    continue;
                }
                $canonicalKey = $this->canonicalizeIdentifierKey($fieldType, $id);
                if (!isset($canonicalToRequested[$canonicalKey])) {
                    $values[] = $canonicalKey;
                }
                $canonicalToRequested[$canonicalKey][] = $id;
            }

            return ['values' => $values, 'paramType' => null, 'canonicalToRequested' => $canonicalToRequested];
        }

        if (
            $fieldType === 'guid'
            || $fieldType === 'uuid'
            || $fieldType === 'uuid_binary'
            || $fieldType === 'uuid_binary_ordered_time'
            || $fieldType === 'ulid'
        ) {
            $pattern = $fieldType === 'ulid'
                ? '/^[0-7][0-9A-HJKMNP-TV-Z]{25}\z/i'
                : '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
            $dbalType = null;
            $platform = null;
            $isBinaryType = false;
            if ($fieldType !== 'guid') {
                try {
                    $connection = $this->entityManager->getConnection();
                    $config = $connection->getConfiguration();
                    // @phpstan-ignore function.alreadyNarrowedType
                    if (method_exists($config, 'getTypeProvider')) {
                        $typeProvider = $config->getTypeProvider();
                        if ($typeProvider->has($fieldType)) {
                            $dbalType = $typeProvider->get($fieldType);
                        }
                    } elseif (Type::hasType($fieldType)) {
                        $dbalType = Type::getType($fieldType);
                    }
                    if ($dbalType !== null) {
                        $platform = $connection->getDatabasePlatform();
                        $isBinaryType = $dbalType->getBindingType() === ParameterType::BINARY;
                        if ($isBinaryType) {
                            $paramType = ArrayParameterType::BINARY;
                        }
                    }
                } catch (\Throwable) {
                    $dbalType = null;
                    $platform = null;
                    $isBinaryType = false;
                    $paramType = null;
                }
            }

            $values = [];
            $fallbackCount = 0;
            $convertedCount = 0;
            foreach ($entityIds as $id) {
                if (preg_match($pattern, $id) !== 1) {
                    continue;
                }
                $canonicalKey = $this->canonicalizeIdentifierKey($fieldType, $id);
                $isFirstForCanonical = !isset($canonicalToRequested[$canonicalKey]);
                $canonicalToRequested[$canonicalKey][] = $id;
                if (!$isFirstForCanonical) {
                    continue;
                }

                if ($dbalType !== null && $platform !== null) {
                    try {
                        $values[] = $dbalType->convertToDatabaseValue($id, $platform);
                        ++$convertedCount;
                        continue;
                    } catch (\Throwable) {
                        if ($isBinaryType) {
                            ++$fallbackCount;
                            // Avoid mixing raw ASCII strings into a BINARY-bound parameter array.
                            continue;
                        }
                    }
                }
                ++$fallbackCount;
                $values[] = $id;
            }

            if ($isBinaryType && $convertedCount === 0 && $fallbackCount > 0) {
                // Every conversion failed; fall back cleanly to string binding with unique canonical IDs.
                $paramType = null;
                foreach ($canonicalToRequested as $requestedList) {
                    $values[] = $requestedList[0];
                }
            }

            return ['values' => $values, 'paramType' => $paramType, 'canonicalToRequested' => $canonicalToRequested];
        }

        $values = [];
        foreach ($entityIds as $id) {
            if ($id === '' || \strlen($id) > 255 || preg_match('//u', $id) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
                continue;
            }
            if (!isset($canonicalToRequested[$id])) {
                $values[] = $id;
            }
            $canonicalToRequested[$id][] = $id;
        }

        return ['values' => $values, 'paramType' => null, 'canonicalToRequested' => $canonicalToRequested];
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
