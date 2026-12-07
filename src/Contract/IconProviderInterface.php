<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Contract;

/**
 * Optional icon provider contract decoupled from concrete icon packages
 * (implemented by the built-in Symfony UX Icons bridge when symfony/ux-icons is installed).
 */
interface IconProviderInterface
{
    public function isAvailable(): bool;

    public function isRemoteSearchAvailable(): bool;

    public function isLockAllowed(): bool;

    /**
     * @return list<string>
     */
    public function getRemotePrefixes(): array;

    /**
     * Renders an icon as safe inline SVG markup, or returns an empty string if unavailable.
     *
     * @param array<string, string|bool> $attributes
     */
    public function render(string $name, array $attributes = []): string;

    /**
     * Checks whether the icon SVG is already imported/locked in the local icon directory.
     */
    public function isIconLocked(string $name): bool;

    /**
     * Searches the Iconify catalog (debounced & cached server-side) and indicates lock status.
     *
     * @return array{
     *     items: list<array{name: string, svg: string, locked: bool}>,
     *     total: int
     * }
     */
    public function searchRemote(string $query, ?string $prefix = null, int $limit = 36): array;

    /**
     * Downloads an Iconify icon and imports/locks its clean SVG into the local icon directory.
     *
     * @return array{locked: bool, alreadyLocked: bool, path: ?string, svg: string}
     */
    public function lockIcon(string $name): array;

    /**
     * Resolves a single icon and returns its preview SVG.
     */
    public function warmAndRender(string $name, int $size = 18): string;
}
