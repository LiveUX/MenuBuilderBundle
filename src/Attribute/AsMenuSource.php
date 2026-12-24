<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsMenuSource
{
    /**
     * @param string|null $key      @deprecated Unused by MenuSourceRegistry; MenuSourceInterface::getKey() is always authoritative
     * @param int         $priority higher priority sources appear first in the editor sidebar
     */
    public function __construct(
        public ?string $key = null,
        public int $priority = 0,
    ) {
    }
}
