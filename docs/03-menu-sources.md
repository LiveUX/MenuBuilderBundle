# 3. Menu Sources & Dynamic Trees

A **Menu Source** connects your application's data (Pages, Categories, Products, Blog Posts, etc.) to the left sidebar of the Menu Builder editor.

Editors can search through thousands of records using fast server-side pagination and click to add them to any menu — and if a page's URL changes later, MenuBuilder resolves the fresh URL automatically!

---

## Creating Your First Menu Source

Implement `MenuSourceInterface` and add the `#[AsMenuSource]` attribute. Symfony auto-discovers it with zero YAML configuration.

```php
<?php

declare(strict_types=1);

namespace App\MenuSource;

use App\Repository\CategoryRepository;
use LiveUX\MenuBuilderBundle\Attribute\AsMenuSource;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Model\MenuSourceItem;
use LiveUX\MenuBuilderBundle\Model\MenuSourceResult;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsMenuSource(priority: 100)]
final readonly class CategoryMenuSource implements MenuSourceInterface
{
    public function __construct(
        private CategoryRepository $repository,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function getKey(): string
    {
        return 'category';
    }

    public function getLabel(): string
    {
        return 'Categories';
    }

    public function getBadgeColor(): string
    {
        return '#4f46e5';
    }

    public function isSearchable(): bool
    {
        return true;
    }

    public function search(string $query = '', int $page = 1, int $limit = 20): MenuSourceResult
    {
        $offset = ($page - 1) * $limit;
        $categories = $this->repository->searchPaginated($query, $limit + 1, $offset);
        $hasMore = count($categories) > $limit;
        $slice = array_slice($categories, 0, $limit);

        $items = [];
        foreach ($slice as $category) {
            $items[] = new MenuSourceItem(
                entityId: (string) $category->getId(),
                label: $category->getName(),
                url: $this->urlGenerator->generate('app_category_show', ['slug' => $category->getSlug()]),
                badge: (string) $category->getProductCount(), // Optional live count pill
            );
        }

        return new MenuSourceResult($items, $page, $limit, $hasMore);
    }

    public function resolveItem(string $entityId): ?MenuSourceItem
    {
        $category = $this->repository->find($entityId);
        if ($category === null) {
            return null; // Signals to the editor that this link is broken
        }

        return new MenuSourceItem(
            entityId: (string) $category->getId(),
            label: $category->getName(),
            url: $this->urlGenerator->generate('app_category_show', ['slug' => $category->getSlug()]),
        );
    }
}
```

### Bonus: High-Speed Batch Resolution (Prevent N+1 Queries)
For large menus, also implement `BatchResolvableMenuSourceInterface` (`resolveItems(array $entityIds): array`) so MenuBuilder fetches all linked entities in a single SQL `WHERE id IN (...)` query instead of one query per menu item.

---

## Importing Entire Category Subtrees

Implement `HierarchicalMenuSourceInterface` (`resolveSubtree(string $entityId, int $maxDepth = 3): array`) to add an **"Add with sub-items"** button next to each category in the Sources panel. One click imports a parent category along with all of its nested child categories.

---

## Dynamic Auto-Syncing Nodes

Want a menu item (for example *"All Categories"*) to **automatically stay in sync** whenever new categories are created in your database?

Implement `DynamicMenuSourceInterface` (`resolveDynamicChildren(?string $parentEntityId = null, int $maxDepth = 3): array`). Editors can drop a **Dynamic Node** into the menu tree, and its child links are generated live from your database (and cached automatically).

---

## Multi-Tenant & Context-Sensitive Sources (`CacheContextAwareMenuSourceInterface`)

By default, resolved menu trees are cached in the shared PSR-6 cache pool (`cache_pool`) by menu code, locale, and Symfony `RequestContext`. If your custom `MenuSourceInterface` returns different URLs, labels, or dynamic children per **tenant, store channel, or permission scope**, implement `CacheContextAwareMenuSourceInterface`:

```php
use LiveUX\MenuBuilderBundle\Contract\CacheContextAwareMenuSourceInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;

final readonly class TenantCategorySource implements MenuSourceInterface, CacheContextAwareMenuSourceInterface
{
    public function isSharedCacheable(): bool
    {
        return true; // Return false to bypass shared PSR-6 cache completely for strictly per-user sources
    }

    public function getCacheContextKey(): string
    {
        return 'tenant=' . $this->tenantContext->getCurrentTenantId();
    }

    // ...
}
```

MenuBuilder automatically isolates shared PSR-6 cache keys, per-request Twig memoization, and HTTP ETags using `getCacheContextKey()`.

---

## Automatic Cache Invalidation with `#[InvalidatesMenuCache]`

When an admin renames a Category or changes its slug, you want the cached menu to refresh immediately. Just add `#[InvalidatesMenuCache]` to your Doctrine Entity:

```php
use LiveUX\MenuBuilderBundle\Attribute\InvalidatesMenuCache;

#[InvalidatesMenuCache(menuCodes: ['main', 'footer'])]
class Category
{
    // ...
}
```

Whenever a `Category` is inserted, updated, or removed via Doctrine, the listed menu caches are cleared automatically!

---

Next up: **[4. Rendering Menus & Templates →](04-rendering-and-templates.md)**
