<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/LiveUX/MenuBuilderBundle/main/docs/images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/LiveUX/MenuBuilderBundle/main/docs/images/banner-light.png">
    <img alt="LiveUX MenuBuilderBundle — Visual Drag & Drop Menu Studio for Symfony UX" src="https://raw.githubusercontent.com/LiveUX/MenuBuilderBundle/main/docs/images/banner-light.png" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://liveux.github.io/MenuBuilderBundle/"><img src="https://img.shields.io/badge/Live_Demo-Interactive_Playground-6366F1?style=for-the-badge&logo=googlechrome&logoColor=white" alt="Try Live Interactive Playground"></a>
  <a href="https://youtu.be/X_r9l-xWM7k"><img src="https://img.shields.io/badge/YouTube-1080p_Showcase-FF0000?style=for-the-badge&logo=youtube&logoColor=white" alt="Watch 1080p Showcase on YouTube"></a>
  <a href="https://packagist.org/packages/liveux/menu-builder-bundle"><img src="https://img.shields.io/packagist/v/liveux/menu-builder-bundle?style=for-the-badge&logo=packagist&logoColor=white&label=Packagist&color=F28D1A" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/liveux/menu-builder-bundle"><img src="https://img.shields.io/packagist/dt/liveux/menu-builder-bundle?style=for-the-badge&logo=packagist&logoColor=white&label=Installs&color=6366F1" alt="Packagist Installs"></a>
  <a href="https://github.com/LiveUX/MenuBuilderBundle/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/LiveUX/MenuBuilderBundle/ci.yml?style=for-the-badge&logo=githubactions&logoColor=white&label=CI" alt="CI Status"></a>
  <a href="https://github.com/LiveUX/MenuBuilderBundle/blob/main/docs/README.md"><img src="https://img.shields.io/badge/Docs-Beginner_Guide-0EA5E9?style=for-the-badge&logo=readthedocs&logoColor=white" alt="Documentation"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20|%207.4%2B%20|%208.x-000000?style=for-the-badge&logo=symfony" alt="Symfony 6.4 | 7.4+ | 8.x"></a>
  <a href="https://www.php.net"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://github.com/LiveUX/MenuBuilderBundle/blob/main/LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=for-the-badge" alt="MIT License"></a>
</p>

# LiveUX MenuBuilderBundle

A modern, zero-dependency **Visual Drag & Drop Menu Studio** for **Symfony 6.4 LTS, 7.4 LTS & 8.x** — built with Symfony UX Stimulus, TwigComponent, and AssetMapper.

> **Try it in your browser (zero backend):** [Open the Interactive Playground](https://liveux.github.io/MenuBuilderBundle/) · **Watch in Full HD:** [YouTube 1080p Walkthrough](https://youtu.be/X_r9l-xWM7k)

<p align="center">
  <a href="https://youtu.be/X_r9l-xWM7k" target="_blank">
    <img src="https://img.youtube.com/vi/X_r9l-xWM7k/maxresdefault.jpg" alt="LiveUX MenuBuilderBundle — Full 1080p YouTube Walkthrough" width="100%">
  </a>
</p>

---

## Features

- **100+ Searchable Multi-Menu Studio** — Create, edit, clone, delete, and switch across hundreds of menus from a compact searchable switcher without cluttering the layout.
- **Zero-Dependency Pointer Drag & Drop** — Smooth desktop and mobile touch tree nesting, indent/outdent controls, cut/place mode, searchable move modal, right-click context menu, bulk actions, and undo/redo.
- **Built-in Skins + Automatic Dark Mode** — `modern`, `bootstrap5`, and `minimal` skins (plus `--lmb-*` CSS custom properties for custom themes) with zero external CSS framework dependencies and full mobile responsiveness.
- **Pluggable Menu Sources (`#[AsMenuSource]`)** — Connect Categories, Pages, Products, Blog Posts, or Symfony Routes with server-side search, pagination, subtree import, and auto-syncing dynamic nodes.
- **5 Ready-to-Use Frontend Presets** — Render menus anywhere with `{{ liveux_menu('main') }}` using `navbar`, `mega` (columns + promo banner cards), `footer`, `mobile_accordion`, or `sitemap` presets, plus Breadcrumbs with Schema.org JSON-LD.
- **Multi-Locale Tabs** — Manage localized menus per language with instant locale switching and 1-click copy from another locale.
- **Draft / Publish & Revision History** — Save server-side drafts, inspect expandable `+ / − / ~` revision diffs, restore snapshots, and preview live layouts before publishing.
- **Live Preview Simulator** — Preview Navbar, Mega Menu, Footer, and Mobile views while simulating visitor roles and scheduled dates.
- **Conditional Visibility** — Toggle visibility, schedule date windows, restrict by Symfony roles, or use optional Symfony ExpressionLanguage rules.
- **Flexible Storage & Smart Caching** — Doctrine DBAL (no Entity boilerplate required) or flat JSON files, PSR-6 caching, HTTP ETag support, and `#[InvalidatesMenuCache]` auto-invalidation.
- **Optional Ecosystem Bridges** — Automatic two-way **`LiveUX\FileManagerBundle`** bridge (visual image picker + delete usage guard), **`symfony/ux-icons`** (live Iconify search + local SVG lock), **`KnpMenuBundle`**, Symfony **`FormType`**, Web Profiler, and 5 CLI commands.

---

## Quick Start

### 1. Install
```bash
composer require liveux/menu-builder-bundle
```

### 2. Render the Visual Editor (Admin)
```twig
<twig:LiveUX:MenuBuilder code="main" />
```

### 3. Render the Menu (Storefront)
```twig
{{ liveux_menu('main') }}
{{ liveux_menu('main', { preset: 'mega' }) }}
{{ liveux_menu('footer', { preset: 'footer' }) }}
```

---

## Documentation

Written step by step from scratch:

1. [Getting Started & Installation](docs/01-getting-started.md)
2. [Configuration Guide](docs/02-configuration.md)
3. [Menu Sources & Dynamic Trees](docs/03-menu-sources.md)
4. [Rendering Menus & Templates](docs/04-rendering-and-templates.md)
5. [Editor Features & Workflows](docs/05-editor-features-and-workflows.md)
6. [Optional Bridges & CLI Commands](docs/06-bridges-and-cli.md)
7. [Changelog](CHANGELOG.md)

## License

MIT License — see [LICENSE](LICENSE).
