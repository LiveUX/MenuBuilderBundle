# Changelog

All notable changes to `liveux/menu-builder-bundle` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - 2026-12-07

### Added
- **Multi-Menu Studio & 100+ Searchable Menu Switcher:** Create, edit, clone, delete, and switch across 100+ menus using a compact searchable popover dropdown (`120` rendered DOM cap + keyboard navigation).
- **Optional Two-Way `LiveUX\FileManagerBundle` Bridge:** Visual image picker & thumbnail preview for `bannerImage` and `extra_fields.*.type: image`, plus automatic `MenuBuilderAssetUsageChecker` delete-guard protection across published and draft menu trees.
- **Responsive Mobile & Touch Studio:** Mobile tab bar, bottom-sheet modals (`86dvh` + safe-area), `@container` narrow-viewport breakpoints (`580px` / `420px`), and anti-zoom touch inputs.
- **Target Insertion Picker:** Choose where new items are inserted (`Root — Bottom`, `Root — Top`, or `Inside: <any node>`).
- **Right-Click Context Menu & A→Z Sorting:** Context menu on tree cards (`+ Add Child`, `+ Add After`, `Sort Children A→Z / Z→A`, `Hide / Show`, `Duplicate`, `Move to…`, `Open in New Tab`, `Delete`) plus a toolbar `A→Z` root sort button.
- **Quick Status Filter Pills:** Instant filtering for `All`, `Hidden`, `Scheduled`, `Broken`, `Duplicate (2×)`, and `Dynamic` nodes.
- **Built-in Symfony `RouteMenuSource` (`app_route`):** Exposes parameterless `GET` Symfony routes in the editor with configurable `include_patterns`, `exclude_patterns`, `label`, and `badge_color`.
- **Enhanced Live Preview Simulator:** Switch between `Navbar`, `Mega Menu`, `Footer`, and `Mobile` presets, simulate visitor roles (`All`, `Guest`, `Member`, `Admin`), and time-travel with a `datetime-local` picker to test scheduled visibility.
- **Mega Menu Promo Banner Card & Column Count:** Configure `megaColumns` (`2 / 3 / 4`) and promo banner card (`bannerImage`, `bannerTitle`, `bannerText`, `bannerUrl`, `bannerCta`) in the editor, live preview modal, and `mega.html.twig` render preset.
- **Live Source Count Badges & Custom Badge Colors:** Added `MenuSourceItem::$badge`, `MenuItemNode::$syncBadge`, `MenuItemNode::$badgeColor`, and extended badge variants (`new`, `promo`, `info`, `warning`, `neutral`, `dark`, `custom`).
- **Audit Log & Expandable Revision Diffs:** Captures `savedBy` from Symfony `TokenStorageInterface` on drafts and revisions, and adds expandable line-by-line `+` / `−` / `~` item labels in the revision history modal.
- **Multi-Locale Tab Bar:** Configure `liveux_menu_builder.locales` (or pass `:locales` to `<twig:LiveUX:MenuBuilder>`) for in-place locale switching via `GET /menu/{code}?locale=...` and a 1-click copy banner when switching to an empty locale.
- **Optional Symfony `ExpressionLanguage` Conditional Visibility:** Added `MenuExpressionEvaluator` and `MenuItemNode::$visibilityExpression` supporting `is_granted()`, `is_authenticated()`, `is_guest()`, `locale`, `path`, `host`, `authenticated`, and `user` (fails closed on invalid expressions).
- **Optional Symfony UX Icons Bridge (`symfony/ux-icons`):** Live Iconify catalog search (`GET /icons`, `GET /icons/preview`), explicit project SVG lock/import (`POST /icons/lock` writing sanitized `assets/icons/<prefix>/<name>.svg`), `MenuIconFinder` (`ux_icons.finder` tag), and `liveux_menu_icon()` Twig helper across all 5 render presets.
- **Enterprise Editor & Rendering Suite:** Server-side Draft/Publish workflow, Optimistic Locking (`expectedVersion` + `409 Conflict`), Revisions with restore, Hierarchical subtree import (`HierarchicalMenuSourceInterface`), Dynamic auto-syncing nodes (`DynamicMenuSourceInterface`), Structural `heading` & `divider` nodes, Duplicate URL/entity detection, Stale label sync, Bulk actions, Cut/Place & Searchable Move modal, Broken link detection & CLI `--fix`, Clone Menu, JSON Export/Import, Breadcrumbs + Schema.org JSON-LD, HTTP ETag (`liveux_menu_etag()`), Doctrine `#[InvalidatesMenuCache]` listener, KnpMenu bridge, Web Profiler DataCollector, and 5 console commands.
