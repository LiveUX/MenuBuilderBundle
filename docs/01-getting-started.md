# 1. Getting Started & Installation

This guide walks you through installing **LiveUX MenuBuilderBundle** step by step, assuming you are setting it up for the very first time.

## What Does MenuBuilderBundle Do?

Instead of hardcoding navigation links inside Twig templates, MenuBuilderBundle gives your admin panel a **visual drag-and-drop menu editor** and gives your frontend a **single Twig helper** (`{{ liveux_menu('main') }}`) to render responsive navbars, mega menus, footers, mobile accordions, and sitemaps.

---

## Requirements

- **PHP** `8.3` or higher
- **Symfony** `6.4 LTS`, `7.2+`, or `8.x`
- **Symfony UX Stimulus & TwigComponent** (installed automatically via Composer)
- **Storage:** Either a SQL database via **Doctrine DBAL** (recommended) or simple **JSON files** (zero database required)

---

## Step 1: Install the Package

Run Composer in your Symfony project directory:

```bash
composer require liveux/menu-builder-bundle
```

If you are not using Symfony Flex recipes, register the bundle in `config/bundles.php`:

```php
return [
    // ...
    LiveUX\MenuBuilderBundle\MenuBuilderBundle::class => ['all' => true],
];
```

---

## Step 2: Import the Editor Routes

Create `config/routes/liveux_menu_builder.yaml` so the visual editor can save menus, switch locales, and search sources:

```yaml
liveux_menu_builder:
    resource: '@MenuBuilderBundle/config/routes.php'
    prefix: /admin/menu-builder
```

> **Tip:** Placing the routes under `/admin/...` lets your existing Symfony `access_control` rules protect the endpoints automatically, in addition to the bundle's built-in `editor_role` check.

---

## Step 3: Create the Basic Configuration

Create `config/packages/liveux_menu_builder.yaml`:

```yaml
liveux_menu_builder:
    # Choose 'doctrine_dbal' (SQL database), 'json' (flat files, no DB needed), or 'memory' (tests)
    storage:
        driver: doctrine_dbal

    # Editor UI look & feel: modern | bootstrap5 | minimal (or custom via --lmb-* CSS variables)
    skin: modern

    # Maximum nesting depth (1 to 10)
    max_depth: 4

    # Optional multi-language tabs in the editor
    locales: ['en', 'tr']

    # Role required to edit/save menus
    security:
        editor_role: ROLE_ADMIN
```

### If You Use `driver: doctrine_dbal`
MenuBuilderBundle automatically creates the `liveux_mb_menus` table (using `storage.table_prefix`, default `liveux_mb_`) on first use (or via your Doctrine migrations). No custom Entity class is required!

### If You Use `driver: json`
Menus are stored as clean JSON files inside `%kernel.project_dir%/var/menu-builder` — ideal for small sites or prototyping without a database.

---

## Step 4: Load Assets (AssetMapper or Webpack Encore)

### Option A: Symfony AssetMapper (Zero Build Step — Recommended)
MenuBuilderBundle exposes its Stimulus controller and stylesheet to AssetMapper automatically. Include the stylesheet in your admin layout:

```twig
<link rel="stylesheet" href="{{ asset('@liveux/menu-builder-bundle/styles/menu_builder.css') }}">
```

And register the Stimulus controller in your `assets/bootstrap.js`:

```js
import MenuBuilderController from '@liveux/menu-builder-bundle/controllers/menu_builder_controller.js';

app.register('liveux--menu-builder', MenuBuilderController);
```

### Option B: Webpack Encore
Import the controller and CSS in your admin entrypoint (`assets/admin.js`):

```js
import MenuBuilderController from '../vendor/liveux/menu-builder-bundle/assets/controllers/menu_builder_controller.js';
import '../vendor/liveux/menu-builder-bundle/assets/styles/menu_builder.css';

app.register('liveux--menu-builder', MenuBuilderController);
```

---

## Step 5: Render the Visual Editor in Your Admin Panel

In any admin Twig template, render the `<twig:LiveUX:MenuBuilder>` component:

```twig
{% extends 'admin/base.html.twig' %}

{% block body %}
    <twig:LiveUX:MenuBuilder code="main" />
{% endblock %}
```

That's it! Open your admin page and you will see:
- The **Multi-Menu Switcher** at the top (create, edit, rename, clone, or switch between 100+ menus)
- The **Sources Panel** on the left (Custom Links, Headings, Dividers, App Routes, and your custom entities)
- The **Interactive Tree Canvas** on the right (drag-and-drop nesting, inline editing, live preview, drafts & revisions)

---

## Step 6: Render the Menu on Your Website

In your frontend layout (`templates/base.html.twig`), call `liveux_menu()`:

```twig
{# Standard responsive navbar #}
{{ liveux_menu('main') }}

{# Mega menu with columns and promo banners #}
{{ liveux_menu('main', { preset: 'mega' }) }}

{# Multi-column footer #}
{{ liveux_menu('footer', { preset: 'footer' }) }}
```

---

## Step 7: Verify Your Setup

Run the built-in diagnostic command to confirm everything is wired properly:

```bash
php bin/console liveux:menu-builder:doctor
```

Next up: **[2. Configuration Guide →](02-configuration.md)**
