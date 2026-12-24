<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\EventListener;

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
    ) {
        $this->pendingByManager = new \WeakMap();

        $normalized = [];
        foreach ($configuredEntities as $entityClass => $codes) {
            $cleanClass = ltrim(trim($entityClass), '\\');
            if ($cleanClass !== '') {
                $normalized[$cleanClass] = $codes;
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
        }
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
        if ($manager !== null) {
            $bucket = $this->pendingByManager[$manager] ?? null;
            unset($this->pendingByManager[$manager]);
            if ($bucket === null || ($manager instanceof EntityManagerInterface && !$manager->isOpen())) {
                return;
            }

            $this->dispatchInvalidations($bucket['all'], array_values($bucket['codes']));

            return;
        }

        if ($this->unscopedPending === null && count($this->pendingByManager) === 0) {
            return;
        }

        $invalidateAll = false;
        $codes = [];
        $buckets = [];
        if ($this->unscopedPending !== null) {
            $buckets[] = $this->unscopedPending;
            $this->unscopedPending = null;
        }
        foreach ($this->pendingByManager as $pendingManager => $bucket) {
            if ($pendingManager instanceof EntityManagerInterface && !$pendingManager->isOpen()) {
                continue;
            }
            $buckets[] = $bucket;
        }
        $this->pendingByManager = new \WeakMap();

        if ($buckets === []) {
            return;
        }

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

    public function reset(): void
    {
        $this->pendingByManager = new \WeakMap();
        $this->unscopedPending = null;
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
            } catch (\Throwable) {
                // Never abort an unrelated business entity flush on transient cache/storage failures.
            }

            return;
        }

        foreach ($codes as $code) {
            try {
                $this->menuManager->invalidateCache($code);
            } catch (\Throwable) {
                // Never abort an unrelated business entity flush on misconfigured codes or transient cache failures.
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
        if ($entity instanceof Proxy) {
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
            if ($instance->menuCodes === []) {
                return [];
            }
            foreach ($instance->menuCodes as $code) {
                $codes[] = $code;
            }
        }

        return $hasTrigger ? $codes : null;
    }
}
