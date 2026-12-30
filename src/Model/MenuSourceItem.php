<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Model;

final readonly class MenuSourceItem implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $routeParams
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $entityId,
        public string $label,
        public string $url = '',
        public ?string $subtitle = null,
        public ?string $route = null,
        public array $routeParams = [],
        public ?string $icon = null,
        public array $metadata = [],
        public ?string $badge = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entityId' => $this->entityId,
            'label' => $this->label,
            'url' => $this->url,
            'subtitle' => $this->subtitle,
            'route' => $this->route,
            'routeParams' => $this->routeParams,
            'icon' => $this->icon,
            'badge' => $this->badge,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * Ensures associative map fields (`routeParams`, `metadata`) always serialize as JSON objects (`{}`).
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'entityId' => $this->entityId,
            'label' => $this->label,
            'url' => $this->url,
            'subtitle' => $this->subtitle,
            'route' => $this->route,
            'routeParams' => (object) $this->routeParams,
            'icon' => $this->icon,
            'badge' => $this->badge,
            'metadata' => (object) $this->metadata,
        ];
    }
}
