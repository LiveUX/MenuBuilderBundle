<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\Proxy;
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

final class MenuCacheDoctrineListener implements ResetInterface
{
    /**
     * @var array<class-string, list<string>|null>
     */
    private array $attributeCache = [];

    /**
     * Pending invalidations weakly keyed by ObjectManager instance so reset/discarded
     * managers are garbage-collected cleanly and never suffer spl_object_id() reuse.
     *
     * @var \WeakMap<ObjectManager, array{all: bool, codes: array<int|string, string>}>
     */
    private \WeakMap $pendingByManager;

    /**
     * Invalidations produced by an inner EntityManager::flush() while an outer DBAL transaction
     * is still uncommitted. Shared PSR-6 version rotation is deferred until the outer transaction
     * commits so concurrent workers cannot cache uncommitted DB state under the new version token.
     *
     * @var \WeakMap<Connection, array{all: bool, codes: array<int|string, string>}>
     */
    private \WeakMap $deferredByConnection;

    /**
     * Pending invalidations for direct/unscoped calls (e.g. handleEntity()).
     *
     * @var array{all: bool, codes: array<int|string, string>}|null
     */
    private ?array $unscopedPending = null;

    /**
     * @var array<string, list<string>>
     */
    private readonly array $configuredEntities;

    /**
     * @param array<string, list<string>> $configuredEntities Map of entity FQCN => menu codes ([] = all)
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        array $configuredEntities = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->pendingByManager = new \WeakMap();
        $this->deferredByConnection = new \WeakMap();
        $this->menuManager->registerPreReadCallback($this->flushCommittedInvalidations(...));

        $normalized = [];
        foreach ($configuredEntities as $entityClass => $codes) {
            $cleanClass = ltrim(trim($entityClass), '\\');
            if ($cleanClass !== '') {
                $normalized[$cleanClass] = self::normalizeCodeList($codes);
            }
        }
        $this->configuredEntities = $normalized;
    }

    public function onFlush(?OnFlushEventArgs $args = null): void
    {
        if ($args === null) {
            $this->reset();

            return;
        }

        $manager = $args->getObjectManager();
        if (!$manager->isOpen()) {
            unset($this->pendingByManager[$manager]);
        }
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->queueEntity($args->getObject(), $args->getObjectManager());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->queueEntity($args->getObject(), $args->getObjectManager());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->queueEntity($args->getObject(), $args->getObjectManager());
    }

    public function postFlush(?PostFlushEventArgs $args = null): void
    {
        $this->flushPendingInvalidations($args?->getObjectManager());
    }

    public function onClear(?OnClearEventArgs $args = null): void
    {
        if ($args === null) {
            $this->reset();

            return;
        }

        $manager = $args->getObjectManager();
        if (!$manager->isOpen()) {
            unset($this->pendingByManager[$manager]);
            // @phpstan-ignore instanceof.alwaysTrue (ObjectManager on ORM 2.x, EntityManagerInterface on ORM 3.x)
            if ($manager instanceof EntityManagerInterface) {
                unset($this->deferredByConnection[$manager->getConnection()]);
            }
        }
    }

    /**
     * Discards deferred invalidations for a rolled-back outer DBAL transaction.
     */
    public function discardDeferredInvalidations(?Connection $connection = null): void
    {
        if ($connection !== null) {
            unset($this->deferredByConnection[$connection]);

            return;
        }

        $this->deferredByConnection = new \WeakMap();
    }

    /**
     * Dispatches any invalidations that were deferred behind an outer DBAL transaction once that
     * transaction has finished committing (`!$connection->isTransactionActive()`).
     */
    public function flushCommittedInvalidations(): void
    {
        if (count($this->deferredByConnection) === 0) {
            return;
        }

        $committedConnections = [];
        $buckets = [];
        foreach ($this->deferredByConnection as $connection => $bucket) {
            if (!$connection->isTransactionActive()) {
                $committedConnections[] = $connection;
                $buckets[] = $bucket;
            }
        }

        if ($buckets === []) {
            return;
        }

        foreach ($committedConnections as $committed) {
            unset($this->deferredByConnection[$committed]);
        }

        $this->dispatchMergedBuckets($buckets);
    }

    /**
     * Immediately invalidates caches for a single entity (for direct invocation or tests).
     */
    public function handleEntity(object $entity): void
    {
        $this->queueEntity($entity, null);
        $this->flushUnscopedInvalidations();
    }

    public function flushPendingInvalidations(?ObjectManager $manager = null): void
    {
        $this->flushCommittedInvalidations();

        if ($manager !== null) {
            $bucket = $this->pendingByManager[$manager] ?? null;
            unset($this->pendingByManager[$manager]);
            if ($bucket === null || ($manager instanceof EntityManagerInterface && !$manager->isOpen())) {
                return;
            }

            if ($manager instanceof EntityManagerInterface && $manager->getConnection()->isTransactionActive()) {
                $this->deferBucketForConnection($manager->getConnection(), $bucket);
                $this->menuManager->reset();

                return;
            }

            $this->dispatchInvalidations($bucket['all'], array_values($bucket['codes']));

            return;
        }

        if ($this->unscopedPending === null && count($this->pendingByManager) === 0) {
            return;
        }

        $buckets = [];
        if ($this->unscopedPending !== null) {
            $buckets[] = $this->unscopedPending;
            $this->unscopedPending = null;
        }
        $hasDeferredInOuterTx = false;
        foreach ($this->pendingByManager as $pendingManager => $bucket) {
            if ($pendingManager instanceof EntityManagerInterface && !$pendingManager->isOpen()) {
                continue;
            }
            if ($pendingManager instanceof EntityManagerInterface && $pendingManager->getConnection()->isTransactionActive()) {
                $this->deferBucketForConnection($pendingManager->getConnection(), $bucket);
                $hasDeferredInOuterTx = true;
                continue;
            }
            $buckets[] = $bucket;
        }
        $this->pendingByManager = new \WeakMap();

        if ($hasDeferredInOuterTx) {
            $this->menuManager->reset();
        }

        if ($buckets === []) {
            return;
        }

        $this->dispatchMergedBuckets($buckets);
    }

    public function reset(): void
    {
        $this->flushCommittedInvalidations();
        $this->pendingByManager = new \WeakMap();
        $this->deferredByConnection = new \WeakMap();
        $this->unscopedPending = null;
    }

    /**
     * @param array{all: bool, codes: array<int|string, string>} $incoming
     */
    private function deferBucketForConnection(Connection $connection, array $incoming): void
    {
        $existing = $this->deferredByConnection[$connection] ?? ['all' => false, 'codes' => []];
        if ($existing['all'] || $incoming['all']) {
            $this->deferredByConnection[$connection] = ['all' => true, 'codes' => []];

            return;
        }

        foreach ($incoming['codes'] as $code) {
            $existing['codes'][$code] = $code;
        }
        $this->deferredByConnection[$connection] = $existing;
    }

    /**
     * @param list<array{all: bool, codes: array<int|string, string>}> $buckets
     */
    private function dispatchMergedBuckets(array $buckets): void
    {
        $invalidateAll = false;
        $codes = [];
        foreach ($buckets as $bucket) {
            if ($bucket['all']) {
                $invalidateAll = true;
                break;
            }
            foreach ($bucket['codes'] as $code) {
                $codes[$code] = $code;
            }
        }

        $this->dispatchInvalidations($invalidateAll, array_values($codes));
    }

    private function flushUnscopedInvalidations(): void
    {
        $bucket = $this->unscopedPending;
        $this->unscopedPending = null;
        if ($bucket === null) {
            return;
        }

        $this->dispatchInvalidations($bucket['all'], array_values($bucket['codes']));
    }

    /**
     * @param list<string> $codes
     */
    private function dispatchInvalidations(bool $invalidateAll, array $codes): void
    {
        if ($invalidateAll) {
            try {
                $this->menuManager->invalidateAllCaches();
            } catch (\Throwable $e) {
                // Never abort an unrelated business entity flush on transient cache/storage failures,
                // while emitting a structured warning log for operational visibility.
                $this->logger?->warning('LiveUX MenuBuilder failed to invalidate all menu caches after Doctrine flush.', [
                    'scope' => 'all',
                    'exception' => $e,
                ]);
            }

            return;
        }

        foreach ($codes as $code) {
            try {
                $this->menuManager->invalidateCache($code);
            } catch (\Throwable $e) {
                // Never abort an unrelated business entity flush on misconfigured codes or transient cache failures.
                $this->logger?->warning('LiveUX MenuBuilder failed to invalidate menu cache after Doctrine flush.', [
                    'menu_code' => $code,
                    'exception' => $e,
                ]);
                continue;
            }
        }
    }

    private function queueEntity(object $entity, ?ObjectManager $manager = null): void
    {
        if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
            unset($this->pendingByManager[$manager]);

            return;
        }

        $bucket = $manager !== null
            ? ($this->pendingByManager[$manager] ?? null)
            : $this->unscopedPending;

        if (($bucket['all'] ?? false) === true) {
            return;
        }

        $class = $this->resolveRealClass($entity);
        $codes = $this->resolveInvalidationCodes($class);
        if ($codes === null) {
            return;
        }

        if ($codes === []) {
            $nextBucket = ['all' => true, 'codes' => []];
        } else {
            $nextBucket = $bucket ?? ['all' => false, 'codes' => []];
            foreach ($codes as $code) {
                $nextBucket['codes'][$code] = $code;
            }
        }

        if ($manager !== null) {
            $this->pendingByManager[$manager] = $nextBucket;
        } else {
            $this->unscopedPending = $nextBucket;
        }
    }

    /**
     * Unwraps Doctrine proxy subclasses so attributes and configured FQCNs always match the real entity class.
     *
     * @return class-string
     */
    private function resolveRealClass(object $entity): string
    {
        $isLazyProxy = $entity instanceof Proxy
            || (interface_exists(\Symfony\Component\VarExporter\LazyObjectInterface::class) && $entity instanceof \Symfony\Component\VarExporter\LazyObjectInterface)
            || str_contains($entity::class, '\\__CG__\\');
        if ($isLazyProxy) {
            $parent = get_parent_class($entity);
            if ($parent !== false) {
                return $parent;
            }
        }

        return $entity::class;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>|null null means entity does not trigger menu invalidation; [] means all menus
     */
    private function resolveInvalidationCodes(string $class): ?array
    {
        if (array_key_exists($class, $this->attributeCache)) {
            return $this->attributeCache[$class];
        }

        $codes = [];
        $hasTrigger = false;
        $rootReflection = new \ReflectionClass($class);
        $reflection = $rootReflection;
        while ($reflection !== false) {
            $classCodes = $this->collectClassInvalidationCodes($reflection);
            if ($classCodes === []) {
                $this->attributeCache[$class] = [];

                return [];
            }

            if ($classCodes !== null) {
                $hasTrigger = true;
                foreach ($classCodes as $code) {
                    $codes[] = $code;
                }
            }

            $reflection = $reflection->getParentClass();
        }

        foreach ($rootReflection->getInterfaces() as $interfaceReflection) {
            $ifaceCodes = $this->collectClassInvalidationCodes($interfaceReflection);
            if ($ifaceCodes === []) {
                $this->attributeCache[$class] = [];

                return [];
            }

            if ($ifaceCodes !== null) {
                $hasTrigger = true;
                foreach ($ifaceCodes as $code) {
                    $codes[] = $code;
                }
            }
        }

        if (!$hasTrigger) {
            $this->attributeCache[$class] = null;

            return null;
        }

        $unique = array_values(array_unique($codes));
        $this->attributeCache[$class] = $unique;

        return $unique;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<string>|null null = no trigger on this class; [] = invalidate all menus
     */
    private function collectClassInvalidationCodes(\ReflectionClass $reflection): ?array
    {
        $codes = [];
        $hasTrigger = false;
        $currentName = $reflection->getName();

        if (array_key_exists($currentName, $this->configuredEntities)) {
            $configured = $this->configuredEntities[$currentName];
            if ($configured === []) {
                return [];
            }
            $hasTrigger = true;
            $codes = $configured;
        }

        foreach ($reflection->getAttributes(InvalidatesMenuCache::class) as $attr) {
            $hasTrigger = true;
            $instance = $attr->newInstance();
            $attrCodes = self::normalizeCodeList($instance->menuCodes);
            if ($attrCodes === []) {
                return [];
            }
            foreach ($attrCodes as $code) {
                $codes[] = $code;
            }
        }

        return $hasTrigger ? $codes : null;
    }

    /**
     * @param array<mixed, mixed> $rawCodes
     *
     * @return list<string>
     */
    private static function normalizeCodeList(array $rawCodes): array
    {
        $clean = [];
        foreach ($rawCodes as $code) {
            if (is_string($code)) {
                $trimmed = trim($code);
                if ($trimmed !== '') {
                    $clean[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($clean));
    }
}
