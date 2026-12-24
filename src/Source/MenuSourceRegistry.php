<?php

declare(strict_types=1);

namespace LiveUX\MenuBuilderBundle\Source;

use LiveUX\MenuBuilderBundle\Contract\DynamicMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\HierarchicalMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;

final class MenuSourceRegistry
{
    /** @var array<string, MenuSourceInterface> */
    private array $sources = [];

    /**
     * @param iterable<MenuSourceInterface> $sources
     */
    public function __construct(iterable $sources = [])
    {
        foreach ($sources as $source) {
            if (!isset($this->sources[$source->getKey()])) {
                $this->register($source);
            }
        }
    }

    public function register(MenuSourceInterface $source): void
    {
        $this->sources[$source->getKey()] = $source;
    }

    public function has(string $key): bool
    {
        return isset($this->sources[$key]);
    }

    public function get(string $key): MenuSourceInterface
    {
        if (!isset($this->sources[$key])) {
            throw new \InvalidArgumentException(sprintf('Unknown menu source "%s".', $key));
        }

        return $this->sources[$key];
    }

    /**
     * @return list<MenuSourceInterface>
     */
    public function all(): array
    {
        return array_values($this->sources);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function describeAll(): array
    {
        return array_map(static fn (MenuSourceInterface $source): array => [
            'key' => $source->getKey(),
            'label' => $source->getLabel(),
            'badgeColor' => $source->getBadgeColor(),
            'searchable' => $source->isSearchable(),
            'hierarchical' => $source instanceof HierarchicalMenuSourceInterface,
            'dynamic' => $source instanceof DynamicMenuSourceInterface,
        ], $this->all());
    }
}
