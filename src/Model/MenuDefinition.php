<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Model;

final readonly class MenuDefinition
{
    /**
     * @param list<MenuItemNode>   $items
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $code,
        public string $name,
        public array $items = [],
        public int $maxDepth = 4,
        public ?string $locale = null,
        public array $metadata = [],
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
    }

    /**
     * @param list<MenuItemNode> $items
     */
    public function withItems(array $items): self
    {
        return new self(
            code: $this->code,
            name: $this->name,
            items: $items,
            maxDepth: $this->maxDepth,
            locale: $this->locale,
            metadata: $this->metadata,
            updatedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function withMetadata(array $metadata): self
    {
        return new self(
            code: $this->code,
            name: $this->name,
            items: $this->items,
            maxDepth: $this->maxDepth,
            locale: $this->locale,
            metadata: $metadata,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Hash of published/live menu definition content (excluding draft/revision metadata).
     * Used for frontend ETags and revision-change detection.
     */
    public function getItemsHash(): string
    {
        $payload = json_encode([
            'code' => $this->code,
            'name' => $this->name,
            'maxDepth' => $this->maxDepth,
            'locale' => $this->locale,
            'items' => array_map(static fn (MenuItemNode $item): array => $item->toArray(), $this->items),
        ], \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

        return substr(hash('sha256', $payload), 0, 16);
    }

    /**
     * Optimistic-locking version hash covering both published items and any pending server draft,
     * so concurrent draft saves or discards are detected as 409 conflicts instead of silent overwrites.
     */
    public function getVersionHash(): string
    {
        $draftItems = isset($this->metadata['draft']) && is_array($this->metadata['draft'])
            ? ($this->metadata['draft']['items'] ?? null)
            : null;

        $payload = json_encode([
            'code' => $this->code,
            'name' => $this->name,
            'maxDepth' => $this->maxDepth,
            'locale' => $this->locale,
            'items' => array_map(static fn (MenuItemNode $item): array => $item->toArray(), $this->items),
            'draft' => $draftItems,
        ], \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

        return substr(hash('sha256', $payload), 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'maxDepth' => $this->maxDepth,
            'locale' => $this->locale,
            'metadata' => $this->metadata,
            'updatedAt' => $this->updatedAt?->format(\DateTimeInterface::ATOM),
            'items' => array_map(static fn (MenuItemNode $item): array => $item->toArray(), $this->items),
        ];
    }
}
