# 4. Rendering Menus & Templates

Displaying a menu on your website takes a single Twig function call. MenuBuilder automatically filters out hidden items, applies schedules and role/expression rules, detects active links & trails (`liveux_menu_is_active()`), and caches the result.

---

## Built-in Render Presets

```twig
{# 1. Standard Horizontal Navbar with Dropdowns (default) #}
{{ liveux_menu('main') }}

{# 2. Mega Menu with Multi-Column Grids & Promo Banner Cards #}
{{ liveux_menu('main', { preset: 'mega' }) }}

{# 3. Multi-Column Footer Navigation #}
{{ liveux_menu('footer', { preset: 'footer' }) }}

{# 4. Mobile Accordion Navigation #}
{{ liveux_menu('main', { preset: 'mobile_accordion' }) }}

{# 5. Full HTML Sitemap Tree #}
{{ liveux_menu('main', { preset: 'sitemap' }) }}
```

### Common Options

```twig
{{ liveux_menu('main', {
    preset: 'navbar',      # navbar | mega | footer | mobile_accordion | sitemap (or any alias in liveux_menu_builder.templates)
    locale: 'en',          # Optional: override current request locale (use null for global menu)
    class: 'site-nav',     # Optional: extra CSS class on the root element
    template: 'menu/custom_nav.html.twig', # Optional: must be registered in liveux_menu_builder.allowed_templates or templates
}) }}
```

> **Security Note:** For defense-in-depth against template injection, `liveux_menu()` only renders built-in presets and templates explicitly allowlisted in `liveux_menu_builder.templates` or `liveux_menu_builder.allowed_templates`. Never pass untrusted request/query parameters into `template`.

---

## Accessing Raw Menu Items in Custom Twig Templates

If you want 100% control over the HTML markup (for Tailwind CSS, Bootstrap 5, or custom components), fetch the resolved tree with `liveux_menu_items()`:

```twig
<nav aria-label="Main Navigation" class="flex gap-6">
    {% for item in liveux_menu_items('main') %}
        {% if item.type == 'divider' %}
            <span class="border-l border-slate-200" aria-hidden="true"></span>
        {% elseif item.type == 'heading' %}
            <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ item.label }}</span>
        {% else %}
            <a
                href="{{ item.url }}"
                {% if item.target %}target="{{ item.target }}"{% endif %}
                {% if item.target == '_blank' %}rel="noopener noreferrer"{% endif %}
                class="{{ liveux_menu_is_active(item) ? 'font-bold text-indigo-600' : 'text-slate-700' }} {{ item.cssClass }}"
            >
                {% if item.icon %}
                    {{ liveux_menu_icon(item.icon, { class: 'w-4 h-4 inline-block mr-1' }) }}
                {% endif %}

                {{ item.label }}

                {% if item.badge is not null and item.badge is not same as('') %}
                    <span class="badge" style="{{ liveux_menu_badge_style(item) }}">
                        {{ item.badge }}
                    </span>
                {% endif %}
            </a>
        {% endif %}
    {% endfor %}
</nav>
```

> **Automatic Contrast:** `liveux_menu_badge_style(item)` composites translucent `#RGBA`/`#RRGGBBAA` hex colors and computes the exact WCAG 2.1 AA text color (`#000000` or `#ffffff`) for any custom hex badge background color.

---

## Breadcrumbs & SEO Schema.org JSON-LD

MenuBuilder can automatically trace the active trail for the current page URL and render accessible breadcrumbs with optional Schema.org `BreadcrumbList` JSON-LD:

```twig
{# Output Schema.org BreadcrumbList JSON-LD script #}
{{ liveux_menu_breadcrumb_jsonld('main') }}

{# Or inspect and render the active trail array yourself #}
{% set trail = liveux_menu_breadcrumb('main') %}
```

---

## HTTP ETag Support

Use `liveux_menu_etag('main')` in Twig or `MenuManager::getMenuEtag()` inside your controllers to build fast `304 Not Modified` HTTP responses whenever a menu hasn't changed:

```php
$etag = $menuManager->getMenuEtag('main', $request->getLocale());
$response->setEtag($etag);
if ($response->isNotModified($request)) {
    return $response;
}
```

---

Next up: **[5. Editor Features & Workflows →](05-editor-features-and-workflows.md)**
