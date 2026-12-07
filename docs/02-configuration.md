# 2. Configuration Guide

All settings live in `config/packages/liveux_menu_builder.yaml`. Every option has a sensible default, so you only need to configure what you want to customize.

## Complete Configuration Example

```yaml
liveux_menu_builder:
    # 1. Where menus are stored
    storage:
        driver: doctrine                         # doctrine | json | in_memory
        table_name: liveux_menus                 # Used when driver is 'doctrine'
        json_dir: '%kernel.project_dir%/var/menus' # Used when driver is 'json'

    # 2. Editor appearance & structure
    skin: modern                                 # modern | linear | minimal | bootstrap | glass | compact
    max_depth: 4                                 # 1..10 nesting levels
    allow_menu_management: true                  # Allow creating/editing/deleting menus from the UI

    # 3. Multi-language support
    locales: ['en', 'tr', 'de']                  # Leave empty [] for single-language sites

    # 4. Access control
    security:
        editor_role: ROLE_ADMIN                  # Symfony role required to open/save the editor

    # 5. Performance & Caching
    cache:
        enabled: true
        ttl: 3600                                # Cache lifetime in seconds

    # 6. Built-in Symfony Route Source (exposes GET routes in the editor)
    route_source:
        enabled: true
        label: 'Application Routes'
        badge_color: '#0ea5e9'
        include_patterns: ['^app_']              # Regex allowlist for route names
        exclude_patterns: ['^_profiler', '^_wdt', '^liveux_']

    # 7. Custom extra fields per menu item
    extra_fields:
        subtitle:
            label: 'Subtitle'
            type: text                           # text | select | checkbox | color | url | image
            placeholder: 'Short description under the link'
        highlight:
            label: 'Featured Link'
            type: checkbox
        heroImage:
            label: 'Promo Image'
            type: image                          # Uses FileManager picker when installed!
        accentColor:
            label: 'Accent Color'
            type: color
        themeStyle:
            label: 'Style'
            type: select
            options:
                default: 'Default'
                pill: 'Rounded Pill'

    # 8. Optional LiveUX FileManagerBundle bridge
    file_manager:
        enabled: true
        profile: 'default'

    # 9. Optional Symfony UX Icons bridge
    ux_icons:
        enabled: true
        icon_dir: '%kernel.project_dir%/assets/icons'
        iconify_search: true
        allow_lock: true
        iconify_prefixes: ['lucide', 'tabler', 'heroicons', 'bi']

    # 10. Custom icon presets (when ux-icons is not used)
    icons: ['home', 'shopping-bag', 'phone', 'mail', 'star']

    # 11. Optional KnpMenuBundle provider bridge
    knp_menu:
        enabled: true
        prefix: 'liveux:'

    # 12. Automatic cache invalidation when Doctrine entities change
    cache_invalidation_entities:
        App\Entity\Category: ['main', 'footer']
        App\Entity\Page: ['main']
```

---

## Key Options Explained Simply

### Storage Drivers (`storage.driver`)
| Driver | Best For | Setup Needed |
| :--- | :--- | :--- |
| `doctrine` | Production websites (MySQL, MariaDB, PostgreSQL, SQLite) | Uses your existing Doctrine DBAL connection |
| `json` | Small sites, file-based CMS, or git-tracked menus | Just a writable folder (`var/menus`) |
| `in_memory` | Automated unit/functional tests | None |

### Built-in UI Skins (`skin`)
- **`modern`** — Clean indigo & crisp card design (default)
- **`linear`** — Sleek monochrome Linear-inspired studio look
- **`minimal`** — Ultra-clean neutral borders for minimal admin panels
- **`bootstrap`** — Matches Bootstrap 5 colors and border radii
- **`glass`** — Frosted glass surfaces with subtle translucency
- **`compact`** — High-density layout for large menus with 100+ items

All skins automatically adapt to **Dark Mode** (`.dark`, `[data-bs-theme="dark"]`, or `[data-lmb-color-scheme="dark"]`).

### Extra Fields (`extra_fields`)
Need to attach extra metadata to menu links (like a subtitle, custom promo image, or style option)? Declare them under `extra_fields` and they appear automatically inside the inline item editor — and are accessible in Twig via `item.extra.subtitle` or `item.extra.heroImage`.

- Using `type: image` renders a **thumbnail preview** and automatically enables the **"Pick Image"** button whenever `liveux/file-manager-bundle` is installed.

---

Next up: **[3. Menu Sources & Dynamic Trees →](03-menu-sources.md)**
