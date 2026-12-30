<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Model;

final readonly class MenuSourceResult implements \JsonSerializable
{
    /**
     * @param list<MenuSourceItem> $items
     */
    public function __construct(
        public array $items,
        public int $page,
        public int $limit,
        public bool $hasMore,
        public ?int $total = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (MenuSourceItem $item): array => $item->toArray(), $this->items),
            'page' => $this->page,
            'limit' => $this->limit,
            'hasMore' => $this->hasMore,
            'total' => $this->total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'items' => $this->items,
            'page' => $this->page,
            'limit' => $this->limit,
            'hasMore' => $this->hasMore,
            'total' => $this->total,
        ];
    }
}
