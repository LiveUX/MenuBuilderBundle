# 4. Rendering Menus & Templates

Displaying a menu on your website takes a single Twig function call. MenuBuilder automatically filters out hidden items, applies schedules and role/expression rules, marks the active trail (`isActive` / `isActiveAncestor`), and caches the result.

---

## Built-in Render Presets

```twig
{# 1. Standard Horizontal Navbar with Dropdowns (default) #}
{{ liveux_menu('main') }}

{# 2. Mega Menu with Multi-Column Grids & Promo Banner Cards #}
{{ liveux_menu('main', { preset: 'mega' }) }}

{# 3. Multi-Column Footer Navigation #}
{{ liveux_menu('footer', { preset: 'footer' }) }}

{# 4. Vertical Sidebar Navigation #}
{{ liveux_menu('docs', { preset: 'sidebar' }) }}

{# 5. Mobile Accordion Drawer #}
{{ liveux_menu('main', { preset: 'mobile' }) }}
```

### Common Options

```twig
{{ liveux_menu('main', {
    preset: 'navbar',      # navbar | mega | footer | sidebar | mobile
    locale: 'en',          # Optional: override current request locale (use null for global menu)
    class: 'site-nav',     # Optional: extra CSS class on the root element
    template: 'menu/custom_nav.html.twig', # Optional: use your own Twig template
}) }}
```

---

## Accessing Raw Menu Items in Custom Twig Templates

If you want 100% control over the HTML markup (for Tailwind CSS, Bootstrap 5, or custom components), fetch the resolved tree with `liveux_menu_items()`:

```twig
<nav aria-label="Main Navigation" class="flex gap-6">
    {% for item in liveux_menu_items('main') %}
        <a
            href="{{ item.url }}"
            target="{{ item.target }}"
            class="{{ item.isActive ? 'font-bold text-indigo-600' : 'text-slate-700' }} {{ item.cssClass }}"
        >
            {% if item.icon %}
                {{ liveux_menu_icon(item.icon, { class: 'w-4 h-4 inline-block mr-1' }) }}
            {% endif %}

            {{ item.label }}

            {% if item.badge %}
                <span class="badge" style="{{ liveux_menu_badge_style(item) }}">
                    {{ item.badge }}
                </span>
            {% endif %}
        </a>
    {% endfor %}
</nav>
```

> **Automatic Contrast:** `liveux_menu_badge_style(item)` computes the exact WCAG-accessible text color (`#111827` or `#ffffff`) for any custom hex badge background color.

---

## Breadcrumbs & SEO Schema.org JSON-LD

MenuBuilder can automatically trace the active trail for the current page URL and render accessible breadcrumbs with optional Schema.org `BreadcrumbList` JSON-LD:

```twig
{# Render HTML breadcrumbs + Schema.org JSON-LD #}
{{ liveux_menu_breadcrumbs('main', { json_ld: true }) }}

{# Or inspect the raw trail array yourself #}
{% set trail = liveux_menu_breadcrumb_items('main') %}
```

---

## HTTP ETag Support

Use `liveux_menu_etag('main')` inside your controllers to build fast `304 Not Modified` HTTP responses whenever a menu hasn't changed:

```php
$etag = $menuManager->getEtag('main', $request->getLocale());
$response->setEtag($etag);
if ($response->isNotModified($request)) {
    return $response;
}
```

---

Next up: **[5. Editor Features & Workflows →](05-editor-features-and-workflows.md)**
