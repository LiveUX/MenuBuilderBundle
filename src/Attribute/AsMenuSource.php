<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsMenuSource
{
    public function __construct(
        public ?string $key = null,
        public int $priority = 0,
    ) {
    }
}
