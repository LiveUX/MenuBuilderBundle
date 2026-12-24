# 5. Editor Features & Workflows

This guide covers all the visual tools built into `<twig:LiveUX:MenuBuilder>` so editors and developers get the most out of it.

---

## 1. Multi-Menu Management (Scales to 100+ Menus)

At the top of the editor sits the **Menu Bar**:
- **Searchable Menu Switcher:** Click the active menu button to search across hundreds of menus by title or slug (`code`), navigate with arrow keys, and switch instantaneously without cluttering the layout.
- **New Menu (`+ New Menu`):** Create a new menu from scratch or start by cloning an existing menu's items and depth settings.
- **Edit Menu (`Edit Menu`):** Rename the menu, adjust its max nesting depth (`1–10`), copy its ready-to-paste `{{ liveux_menu('code') }}` Twig snippet, or delete the menu.

To lock the editor to a single menu (hiding the top menu bar), pass `:allowMenuManagement="false"`:

```twig
<twig:LiveUX:MenuBuilder code="main" :allowMenuManagement="false" />
```

---

## 2. Building & Reordering Trees

- **Drag & Drop:** Grab any item's handle to reorder it or drop it right-indented to nest it as a child (works on desktop mouse and mobile touch).
- **Target Insertion Picker:** Choose whether newly added items go to *Root — Bottom*, *Root — Top*, or *Inside* any specific parent node.
- **Cut / Place & Searchable Move Modal:** Prefer keyboard or mobile-friendly moves? Use **Move to…** to search for any target node and place the item before, after, or inside it.
- **Right-Click Context Menu:** Right-click any card to add a child, sort children `A→Z / Z→A`, hide/show, duplicate, move, or delete.
- **Bulk Actions:** Select multiple items to show, hide, or delete them in one click.
- **Quick Filter Pills:** Instantly filter the tree by `Hidden`, `Scheduled`, `Broken`, `Duplicate (2×)`, or `Dynamic` items.

---

## 3. Multi-Locale Editing

Configure `locales: ['en', 'tr', 'de']` (or pass `:locales="['en', 'tr']"` on the component):
- Switch languages in place with the **Locale Tab Bar** — each tab shows its live item count and draft dot.
- When switching to an empty language, a 1-click **"Copy from another locale"** banner lets you duplicate the structure immediately.

---

## 4. Draft / Publish & Revision History

- **Save Draft:** Store work-in-progress changes on the server without affecting your live website.
- **Publish:** Push the live tree to visitors with optimistic-locking protection (prevents two admins from silently overwriting each other).
- **Revisions & Diff:** Open **History** to inspect past snapshots with expandable `+ Added` / `− Removed` / `~ Changed` item diffs and restore any revision in one click.

---

## 5. Live Preview Simulator

Click **Preview** in the toolbar to test your menu before publishing:
- Switch between **Navbar**, **Mega Menu**, **Footer**, and **Mobile** layouts.
- Simulate visitor roles (**All**, **Guest**, **Member**, **Admin**).
- Time-travel with the **Date/Time Simulator** to preview scheduled campaign links.

---

## 6. Conditional Visibility (Roles, Schedule & Expressions)

Every menu item supports:
- **Visibility Toggle:** Quickly hide an item without deleting it.
- **Schedule Window:** Show an item only between `Visible From` and `Visible Until` dates.
- **Role Restrictions:** Limit links to specific Symfony roles (`ROLE_USER`, `ROLE_ADMIN`, custom roles).
- **ExpressionLanguage Rules** *(when `symfony/expression-language` is installed)*: Write dynamic rules such as `is_authenticated() and locale == 'en'`.

---

## 7. Embedding Inside a Symfony Form

Need to store a menu tree directly inside a Doctrine entity JSON column (for example, a landing page's custom navigation)? Use `MenuBuilderType`:

```php
use LiveUX\MenuBuilderBundle\Form\MenuBuilderType;

$builder->add('customNavigation', MenuBuilderType::class, [
    'return_type' => 'array', // Use 'array' for Doctrine json columns (default: 'json' string)
    'max_depth' => 3,
    'skin' => 'minimal',
]);
```

---

Next up: **[6. Optional Bridges & CLI Commands →](06-bridges-and-cli.md)**
