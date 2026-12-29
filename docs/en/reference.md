---
sidebar_position: 4
---

# Reference

[sSeo documentation](README.md) · [User guide](user-guide.md) · [Developer guide](developer-guide.md)

## Access

A manager session and `access_permissions` are required. Resource SEO requires edit permission for that resource. Global permissions apply to all sites.

| sSeo | Evolution CMS |
| --- | --- |
| Settings and analytics | `sseo.manage_settings` |
| Redirects | `sseo.manage_redirects` |
| `robots.txt` | `sseo.manage_files` |
| Meta templates (PRO) | `sseo.manage_templates` + `sseo_pro` |

## Settings

`config/sSeoSettings.php` → `core/custom/config/seiger/settings/sSeo.php`

A nonempty `redirect_trusted_origins` replaces the list from `valid_hostnames` and sMultisite. Automatic GET and HEAD redirects and automatic canonical URLs require a trusted origin. An explicit absolute canonical may use another HTTP(S) domain.

Paths under `redirect_skip_prefixes` bypass automatic redirects. For `redirect_preserve_prefixes`, the path and query survive protocol or WWW changes. Snippets are off by default. Allow only trusted names. Tags in substituted values remain literal.

```php
'redirect_trusted_origins' => ['https://example.com'],
'redirect_skip_prefixes' => ['partner/return'],
'redirect_preserve_prefixes' => ['catalog/feed'],
'force_lowercase' => false,
'template_snippet_allowlist' => [],
```

| Configuration | PHP |
| --- | --- |
| Google Tag Manager / GA4 | `gtm_container_id` / `ga4_measurement_id` |
| WWW | `manage_www` (0, 1, 2) |
| `noindex` | `noindex_get` |
| `canonical` | `paginates_get` (`page`) |
| Redirects | `redirects_enabled` |
| `sitemap.xml` | `generate_sitemap` |
| sCommerce | `product_attribute_aliases` |
| Meta | `meta_tags_mode` (`replace` / `fill`) |

## Resources

- `resource_id`, `resource_type` (`document` / `product` / `article`), `domain_key`
- `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`
- `robots` — `index,follow` / `noindex,follow` / `noindex,nofollow`
- `exclude_from_sitemap`, `priority` (0.0–1.0), `changefreq` (`always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly`, `never`)
- sArticles 2.x — `seo.meta_title` / `seo.uk.meta_title` (sLang)

## Events

- `evolution.OnLoadSettings` → `RedirectGuard`
- `evolution.OnPageNotFound` → `s_redirects`, sMultisite
- `evolution.OnWebPagePrerender` → `sSeo::headInjection()`
- `evolution.OnRenderSeoFields`, `evolution.OnDocFormRender`, `evolution.OnDocFormSave`
- `evolution.sArticlesAfterContentSave`, `evolution.sCommerceAfterProductContentSave`
- `sSeo.FieldsRender` → `resource_id`, `resource_type`, `lang`, `domain_key`, `fields`

Livewire dispatches the corresponding event after a successful save. For robots.txt it also dispatches `evo-ui:form.saved` with `preset` set to `sseo.robots`.

- `robots.txt` → `sSeo.RobotsSaved`
- Meta templates → `sSeo.TemplatesSaved`
