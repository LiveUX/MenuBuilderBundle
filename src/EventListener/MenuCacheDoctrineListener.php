<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\EventListener;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\Persistence\Proxy;
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;
use LiveUX\MenuBuilderBundle\Exception\InvalidMenuTreeException;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use Symfony\Contracts\Service\ResetInterface;

final class MenuCacheDoctrineListener implements ResetInterface
{
    /**
     * @var array<class-string, list<string>|null>
     */
    private array $attributeCache = [];

    private bool $pendingInvalidateAll = false;

    /**
     * @var array<string, bool>
     */
    private array $pendingCodes = [];

    /**
     * @param array<string, list<string>> $configuredEntities Map of entity FQCN => menu codes ([] = all)
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly array $configuredEntities = [],
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->queueEntity($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->queueEntity($args->getObject());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $this->queueEntity($args->getObject());
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->flushPendingInvalidations();
    }

    public function onClear(): void
    {
        $this->reset();
    }

    /**
     * Immediately invalidates caches for a single entity (for direct invocation or tests).
     */
    public function handleEntity(object $entity): void
    {
        $this->queueEntity($entity);
        $this->flushPendingInvalidations();
    }

    public function flushPendingInvalidations(): void
    {
        if (!$this->pendingInvalidateAll && $this->pendingCodes === []) {
            return;
        }

        $invalidateAll = $this->pendingInvalidateAll;
        $codes = array_keys($this->pendingCodes);
        $this->pendingInvalidateAll = false;
        $this->pendingCodes = [];

        if ($invalidateAll) {
            $this->menuManager->invalidateAllCaches();

            return;
        }

        foreach ($codes as $code) {
            try {
                $this->menuManager->invalidateCache($code);
            } catch (InvalidMenuTreeException|\InvalidArgumentException) {
                // Never abort an unrelated business entity flush if an attribute contains a misconfigured menu code.
                continue;
            }
        }
    }

    public function reset(): void
    {
        $this->pendingInvalidateAll = false;
        $this->pendingCodes = [];
    }

    private function queueEntity(object $entity): void
    {
        if ($this->pendingInvalidateAll) {
            return;
        }

        $class = $this->resolveRealClass($entity);
        $codes = $this->resolveInvalidationCodes($class);
        if ($codes === null) {
            return;
        }

        if ($codes === []) {
            $this->pendingInvalidateAll = true;
            $this->pendingCodes = [];

            return;
        }

        foreach ($codes as $code) {
            $this->pendingCodes[$code] = true;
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
        if (array_key_exists($class, $this->configuredEntities)) {
            return $this->configuredEntities[$class];
        }

        if (array_key_exists($class, $this->attributeCache)) {
            return $this->attributeCache[$class];
        }

        $codes = [];
        $hasTrigger = false;
        $reflection = new \ReflectionClass($class);
        while ($reflection !== false) {
            $classCodes = $this->collectClassInvalidationCodes($reflection, $class);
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
    private function collectClassInvalidationCodes(\ReflectionClass $reflection, string $rootClass): ?array
    {
        $codes = [];
        $hasTrigger = false;
        $currentName = $reflection->getName();

        if ($currentName !== $rootClass && array_key_exists($currentName, $this->configuredEntities)) {
            $parentConfigured = $this->configuredEntities[$currentName];
            if ($parentConfigured === []) {
                return [];
            }
            $hasTrigger = true;
            $codes = $parentConfigured;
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
