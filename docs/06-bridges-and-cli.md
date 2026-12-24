# 6. Optional Bridges & CLI Commands

MenuBuilderBundle has zero hard dependencies on other UI packages, yet automatically connects to popular Symfony and LiveUX bundles when they are installed.

---

## 1. LiveUX FileManagerBundle Bridge (Two-Way)

When [`liveux/file-manager-bundle`](https://github.com/LiveUX/FileManagerBundle) is installed, MenuBuilder enables a **two-way integration** automatically:

1. **Visual Image Picker in the Editor:**
   Mega-menu promo banner fields (`bannerImage`) and any custom `extra_fields` with `type: image` automatically display a live thumbnail preview and a **"Browse Media"** button that opens FileManager's dialog picker.
2. **Delete Usage Guard:**
   `MenuBuilderAssetUsageChecker` registers with FileManager's usage guard automatically. If an admin attempts to delete an image or folder referenced by any published or draft menu item, FileManager warns them before deletion.

Customize or disable the bridge in `config/packages/liveux_menu_builder.yaml`:

```yaml
liveux_menu_builder:
    file_manager:
        enabled: true
        profile: 'default'
```

You can also override the profile per component instance:

```twig
<twig:LiveUX:MenuBuilder code="main" fileManagerProfile="marketing" />
```

---

## 2. Symfony UX Icons Bridge (`symfony/ux-icons`)

When `symfony/ux-icons` is installed:
- Editors can search the **Iconify** catalog (`lucide`, `tabler`, `heroicons`, `bi`, etc.) live inside the item editor.
- Clicking **Lock** (or keeping **"Import & lock selected icon locally"** enabled) downloads and sanitizes the SVG straight into `assets/icons/<prefix>/<name>.svg`.
- `MenuIconFinder` integrates with `ux:icons:lock` and `ux:icons:warm-cache`.
- Render crisp inline SVGs in any template via `{{ liveux_menu_icon(item.icon) }}`.

---

## 3. KnpMenuBundle Bridge (`knplabs/knp-menu-bundle`)

When `knplabs/knp-menu-bundle` is installed, MenuBuilder auto-registers a KnpMenu provider with the `liveux:` prefix:

```twig
{{ knp_menu_render('liveux:main') }}
```

---

## 4. Symfony Web Profiler Integration

In `dev` mode, MenuBuilder adds a dedicated panel to the Symfony Web Debug Toolbar showing rendered menus, cache hits/misses, item counts, and render timings.

---

## 5. Console Commands

| Command | Description | Example |
| :--- | :--- | :--- |
| `liveux:menu-builder:doctor` | Inspect storage driver, skin, bridges (`FileManager`, `UX Icons`, `ExpressionLanguage`), and registered menu sources | `php bin/console liveux:menu-builder:doctor` |
| `liveux:menu-builder:cache-clear` | Clear cached menu trees (all menus or a specific `code` argument) | `php bin/console liveux:menu-builder:cache-clear main` |
| `liveux:menu-builder:check-broken` | Scan menus for deleted/missing source entities (pass `--fix` to prune) | `php bin/console liveux:menu-builder:check-broken --fix` |
| `liveux:menu-builder:export` | Export a menu definition to JSON (stdout or file) | `php bin/console liveux:menu-builder:export main > main.json` |
| `liveux:menu-builder:import` | Validate and import a menu definition from a JSON file | `php bin/console liveux:menu-builder:import main.json` |
