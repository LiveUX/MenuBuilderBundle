# Changelog

All notable changes to `liveux/menu-builder-bundle` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.5] - 2026-12-24

### Fixed
- **Symfony 6.4 LTS Compatibility:** Fixed PHPStan Level 9 `TreeBuilder::getRootNode()` / `NodeBuilder` chaining type narrowing in `Configuration` and `MenuBuilderBundle::configure()`, and updated `DeepAuditRegressionTest` to support Symfony 6.4's parameterless `MergeExtensionConfigurationPass` and kernel parameters (`kernel.environment`, `kernel.debug`, `kernel.build_dir`, `kernel.cache_dir`).
- **GitHub Actions CI Matrix:** Updated tested Symfony branches from EOL `7.2.*` / `8.0.*` to actively maintained **`6.4.*`**, **`7.4.*`**, and **`8.2.*`** so Composer security advisory blocking passes across all 5 PHP/Symfony matrix jobs.

## [0.1.4] - 2026-12-24

### Added
- `RouteUrlResolver` supporting Symfony route URL generation with safe scalar `routeParams` and include/exclude pattern enforcement.
- Query-only relative URL active-link matching (e.g. `?page=2`, `?page=2#results`) in `MenuBuilderExtension::isNodeActive()`.
- `.gitattributes` with LF normalization and `export-ignore` rules so Composer dist archives exclude `tests/`, `docs/`, `demo/`, and CI/QA configs.
- Explicit direct runtime requirements (`psr/cache`, `symfony/http-kernel`, `symfony/options-resolver`, `twig/twig`) in `composer.json`.
- Dedicated translation keys (`discard_server_draft_confirm`, `menu_name_required`, `indent`, `draft_mode_badge`) across `en` and `tr` catalogs with 100% JS ↔ Twig ↔ YAML key parity.

### Changed
- **Dynamic Tree N+1 & DoS Protection:** Added bounded candidate scan budget (`MAX_DYNAMIC_NODES * 2`) and `warmRemainingLevelSlice()` batch pre-warming in `MenuManager` so unpublished/unresolved dynamic trees never fall back to per-node N+1 SQL queries.
- **Storefront Rendering Performance:** Added per-request normalized `activeRequestSnapshot` caching, zero-`parse_url()` fast path for standard `/...` relative links, single-pass `parse_url()` evaluation in `MenuBuilderExtension`, and zero-clone identity guards in `MenuManager::resolveUrls()`.
- **120Hz/240Hz GPU Drag & Drop Engine:** Coalesced `moveGhost()`, `updateAutoScroll()`, and `evaluateDropTarget()` into a single `requestAnimationFrame` tick, switched `.lmb-drag-ghost` to GPU-composited `translate3d(...)` with transformed-ancestor (`modal` / `offcanvas`) origin compensation, and added `O(depth)` `treeIndex` parent-chain lookups for `isDescendant()`.
- **LiveUX Web Profiler Hub Resilience:** Added pre-existing/aliased `liveux.profiler.hub_collector` panel merging in `LiveUXProfilerHubPass`, `unserialize()`-safe property initialization, exception isolation on sibling collectors, boolean/`gray` metric badge formatting, and default first-tab activation in `liveux_hub.html.twig`.
- `MenuManager::getOrCreateMenu()` now inherits sibling menu display name and `maxDepth` when opening an uninitialized locale variant.
- `MenuBuilderExtension::renderBreadcrumbJsonLd()` skips non-final trail items without a navigable URL (such as `heading` / `#` wrappers) for Schema.org / Google Rich Results compliance.
- `navbar.html.twig` and `mega.html.twig` now apply `is-active-ancestor` on `heading` items with active descendants.
- Form Mode hides the standalone `Unsaved` badge (`dirtyBadge`) when there is no independent Save button.
- Dark mode stylesheet now sets `color-scheme: dark` for native controls and constrains `.lmb-toast` width with `overflow-wrap: anywhere`.

### Fixed
- **Security & Validation Parity:** Hardened PHP/JS URL sanitization (HTML-entity decoding, `?query` and backslash parity), SVG `<style>` / `style=""` URL & `@import` stripping, non-finite JSON float (`INF`/`NAN`) rejection, strict optional JSON field typing (`locale`, `expectedVersion`, `fromCode`, `fromLocale`), whitespace-padded dot-segment `entityId`/`parentId` blocking, malformed UTF-8 guards (API + ETag), `%env(...)%` DI placeholder preservation, and closed/nested Doctrine `EntityManager` cache invalidation (`WeakMap` scoping).
- **Storage Concurrency & Cross-Database Portability:** Hardened `DoctrineDbalMenuStorage` locking-read `FOR UPDATE` retries on primary-key replacement, case-insensitive SQL collation checks in `hasCode()`/`insertIfAbsent()`, Oracle `NULL` global-locale normalization, and atomic `JsonFileMenuStorage` writes.
- **Frontend Stability & Async Race Guards:** Fixed Undo/Redo clean-snapshot `dirty` tracking, `brokenIds`/`staleLabels` preservation across undo/redo and duplication, `AbortController` ownership and `menuContextEpoch` isolation across `save`/`updateMenu`/`deleteCurrentMenu`/`lockServerIcon`, in-flight icon lock button state restoration, `Ctrl+S` guard on `.is-invalid` fields, `selectMode` reset on menu/locale switch, `cleanBrokenItems()` nested broken count, and fail-closed `confirmAction()` confirmation prompts.
- **CI Matrix:** Enabled `symfony/flex` in GitHub Actions so Symfony 6.4 LTS, 7.2, and 8.0 matrix legs are genuinely installed and verified.

## [0.1.3] - 2026-12-10

### Changed
- Hardened storage concurrency (MySQL `REPEATABLE READ` `FOR UPDATE` locking reads, PostgreSQL savepoint recovery, SQL Server ASCII JSON, CI-collation case checks, atomic JSON file writes, symlink/TOCTOU guards), WCAG 2.1 AA contrast across all light/dark skins, and Symfony 8.2 AssetMapper compatibility.

## [0.1.2] - 2026-12-09

### Added
- Unified **LiveUX Web Profiler Hub** (`LiveUXHubDataCollector` + `LiveUXProfilerHubPass`) consolidating LiveUX bundle diagnostics alongside the dedicated MenuBuilder profiler panel.

## [0.1.1] - 2026-12-08

### Fixed
- Cross-platform local SVG icon resolution, `MenuBuilderAssetUsageChecker` FileManager bridge refinements, and multi-locale/multi-menu editor UX polish.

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
