<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Exception;

final class MenuAlreadyExistsException extends \RuntimeException
{
    public function __construct(
        public readonly string $menuCode,
        ?string $message = null,
    ) {
        parent::__construct($message ?? sprintf('A menu with code "%s" already exists.', $menuCode));
    }
}
