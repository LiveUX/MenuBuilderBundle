# LiveUX MenuBuilderBundle Documentation

Welcome! This documentation is written so you can go from **zero to a production-ready visual menu system in Symfony** in just a few minutes — even if you have never built a menu manager before.

## Reading Guide

1. **[Getting Started & Installation](01-getting-started.md)**
   Requirements, Composer installation, routes, assets, database setup, and rendering your first visual editor & storefront menu.
2. **[Configuration Guide](02-configuration.md)**
   Every YAML option explained in plain English — storage drivers, UI skins, max depth, multi-locale setup, custom fields (including `image`), and integrations.
3. **[Menu Sources & Dynamic Trees](03-menu-sources.md)**
   How to connect your own Symfony entities (Categories, Pages, Products, Blog Posts) so editors can pick them with live search, import whole subtrees, or auto-sync dynamic nodes.
4. **[Rendering Menus & Templates](04-rendering-and-templates.md)**
   Display your menus anywhere with `liveux_menu()` using 5 built-in presets (`navbar`, `mega`, `footer`, `mobile_accordion`, `sitemap`), breadcrumbs with Schema.org JSON-LD, HTTP ETag caching, and custom Twig templates.
5. **[Editor Features & Workflows](05-editor-features-and-workflows.md)**
   Managing 100+ menus with the searchable switcher, drag-and-drop nesting, multi-language editing, Draft/Publish & Revision Diffs, Live Preview simulator, conditional visibility, and Symfony Form integration.
6. **[Optional Bridges & CLI Commands](06-bridges-and-cli.md)**
   Connecting `LiveUX\FileManagerBundle` (image picker + delete guard), `symfony/ux-icons` (Iconify search + local SVG lock), `KnpMenuBundle`, Web Profiler, and all 5 console commands.

---

## Try It Without Installing

Want to see the editor in action first? Open the **[Interactive Live Playground](https://liveux.github.io/MenuBuilderBundle/)** right in your browser (or open `demo/index.html` locally — no PHP server required).
