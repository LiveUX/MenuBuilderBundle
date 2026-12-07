<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Exception;

final class MenuVersionConflictException extends \RuntimeException
{
    public function __construct(
        public readonly string $currentVersion,
        string $message = 'Menu was modified by another session. Reload or confirm overwrite.',
    ) {
        parent::__construct($message);
    }
}
