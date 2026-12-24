<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Model;

final readonly class MenuItemNode implements \JsonSerializable
{
    /**
     * @param array<string, mixed>  $routeParams
     * @param list<string>          $roles
     * @param array<string, string> $attributes
     * @param array<string, mixed>  $extra
     * @param list<self>            $children
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $label,
        public string $url = '',
        public ?string $route = null,
        public array $routeParams = [],
        public ?string $entityId = null,
        public string $target = '_self',
        public ?string $icon = null,
        public ?string $badge = null,
        public string $badgeVariant = 'new',
        public string $cssClass = '',
        public bool $visible = true,
        public array $roles = [],
        public array $attributes = [],
        public array $extra = [],
        public array $children = [],
        public ?string $visibleFrom = null,
        public ?string $visibleUntil = null,
        public bool $hideOnMobile = false,
        public bool $hideOnDesktop = false,
        public bool $syncLabel = false,
        public bool $dynamic = false,
        public bool $syncBadge = false,
        public ?string $badgeColor = null,
        public ?string $visibilityExpression = null,
    ) {
    }

    /**
     * @param list<self> $children
     */
    public function withChildren(array $children): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            label: $this->label,
            url: $this->url,
            route: $this->route,
            routeParams: $this->routeParams,
            entityId: $this->entityId,
            target: $this->target,
            icon: $this->icon,
            badge: $this->badge,
            badgeVariant: $this->badgeVariant,
            cssClass: $this->cssClass,
            visible: $this->visible,
            roles: $this->roles,
            attributes: $this->attributes,
            extra: $this->extra,
            children: $children,
            visibleFrom: $this->visibleFrom,
            visibleUntil: $this->visibleUntil,
            hideOnMobile: $this->hideOnMobile,
            hideOnDesktop: $this->hideOnDesktop,
            syncLabel: $this->syncLabel,
            dynamic: $this->dynamic,
            syncBadge: $this->syncBadge,
            badgeColor: $this->badgeColor,
            visibilityExpression: $this->visibilityExpression,
        );
    }

    public function withResolvedUrl(string $url): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            label: $this->label,
            url: $url,
            route: $this->route,
            routeParams: $this->routeParams,
            entityId: $this->entityId,
            target: $this->target,
            icon: $this->icon,
            badge: $this->badge,
            badgeVariant: $this->badgeVariant,
            cssClass: $this->cssClass,
            visible: $this->visible,
            roles: $this->roles,
            attributes: $this->attributes,
            extra: $this->extra,
            children: $this->children,
            visibleFrom: $this->visibleFrom,
            visibleUntil: $this->visibleUntil,
            hideOnMobile: $this->hideOnMobile,
            hideOnDesktop: $this->hideOnDesktop,
            syncLabel: $this->syncLabel,
            dynamic: $this->dynamic,
            syncBadge: $this->syncBadge,
            badgeColor: $this->badgeColor,
            visibilityExpression: $this->visibilityExpression,
        );
    }

    public function withLabel(string $label): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            label: $label,
            url: $this->url,
            route: $this->route,
            routeParams: $this->routeParams,
            entityId: $this->entityId,
            target: $this->target,
            icon: $this->icon,
            badge: $this->badge,
            badgeVariant: $this->badgeVariant,
            cssClass: $this->cssClass,
            visible: $this->visible,
            roles: $this->roles,
            attributes: $this->attributes,
            extra: $this->extra,
            children: $this->children,
            visibleFrom: $this->visibleFrom,
            visibleUntil: $this->visibleUntil,
            hideOnMobile: $this->hideOnMobile,
            hideOnDesktop: $this->hideOnDesktop,
            syncLabel: $this->syncLabel,
            dynamic: $this->dynamic,
            syncBadge: $this->syncBadge,
            badgeColor: $this->badgeColor,
            visibilityExpression: $this->visibilityExpression,
        );
    }

    public function withBadge(?string $badge): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            label: $this->label,
            url: $this->url,
            route: $this->route,
            routeParams: $this->routeParams,
            entityId: $this->entityId,
            target: $this->target,
            icon: $this->icon,
            badge: $badge,
            badgeVariant: $this->badgeVariant,
            cssClass: $this->cssClass,
            visible: $this->visible,
            roles: $this->roles,
            attributes: $this->attributes,
            extra: $this->extra,
            children: $this->children,
            visibleFrom: $this->visibleFrom,
            visibleUntil: $this->visibleUntil,
            hideOnMobile: $this->hideOnMobile,
            hideOnDesktop: $this->hideOnDesktop,
            syncLabel: $this->syncLabel,
            dynamic: $this->dynamic,
            syncBadge: $this->syncBadge,
            badgeColor: $this->badgeColor,
            visibilityExpression: $this->visibilityExpression,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->baseFields(),
            'routeParams' => $this->routeParams,
            'attributes' => $this->attributes,
            'extra' => $this->extra,
            'children' => array_map(static fn (self $child): array => $child->toArray(), $this->children),
        ];
    }

    /**
     * Ensures associative map fields always serialize as JSON objects (`{}`), even when empty
     * or containing sequential numeric keys such as `'0'`, without O(N*D) redundant array recursion.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            ...$this->baseFields(),
            'routeParams' => (object) $this->routeParams,
            'attributes' => (object) $this->attributes,
            'extra' => (object) $this->extra,
            'children' => $this->children,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function baseFields(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'label' => $this->label,
            'url' => $this->url,
            'route' => $this->route,
            'entityId' => $this->entityId,
            'target' => $this->target,
            'icon' => $this->icon,
            'badge' => $this->badge,
            'badgeVariant' => $this->badgeVariant,
            'badgeColor' => $this->badgeColor,
            'cssClass' => $this->cssClass,
            'visible' => $this->visible,
            'visibleFrom' => $this->visibleFrom,
            'visibleUntil' => $this->visibleUntil,
            'hideOnMobile' => $this->hideOnMobile,
            'hideOnDesktop' => $this->hideOnDesktop,
            'syncLabel' => $this->syncLabel,
            'syncBadge' => $this->syncBadge,
            'dynamic' => $this->dynamic,
            'visibilityExpression' => $this->visibilityExpression,
            'roles' => $this->roles,
        ];
    }
}
