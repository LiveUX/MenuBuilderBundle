<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Attribute;

/**
 * Tag Doctrine entities with this attribute to automatically invalidate menu caches
 * when instances of the entity are created, updated, or deleted.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class InvalidatesMenuCache
{
    /**
     * @param list<string> $menuCodes empty array invalidates all stored menus
     */
    public function __construct(
        public array $menuCodes = [],
    ) {
    }
}
