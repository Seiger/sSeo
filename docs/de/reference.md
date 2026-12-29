---
sidebar_position: 4
---

# Referenz

[sSeo-Dokumentation](README.md) · [Benutzerhandbuch](user-guide.md) · [Entwicklerhandbuch](developer-guide.md)

## Zugriff

Vorausgesetzt werden eine Manager-Sitzung und `access_permissions`. Für die SEO-Felder ist das Bearbeitungsrecht der Ressource erforderlich. Globale Rechte gelten für alle Websites.

| sSeo | Evolution CMS |
| --- | --- |
| Einstellungen und Analyse | `sseo.manage_settings` |
| Weiterleitungen | `sseo.manage_redirects` |
| `robots.txt` | `sseo.manage_files` |
| Meta-Vorlagen (PRO) | `sseo.manage_templates` + `sseo_pro` |

## Einstellungen

`config/sSeoSettings.php` → `core/custom/config/seiger/settings/sSeo.php`

Ein nicht leeres `redirect_trusted_origins` ersetzt die Liste aus `valid_hostnames` und sMultisite. Automatische GET- und HEAD-Weiterleitungen sowie automatische kanonische URLs benötigen einen vertrauenswürdigen Ursprung. Eine explizite absolute kanonische URL darf eine andere HTTP(S)-Domain verwenden.

Pfade unter `redirect_skip_prefixes` umgehen automatische Weiterleitungen. Bei `redirect_preserve_prefixes` bleiben Pfad und Abfrage auch bei Protokoll- oder WWW-Wechsel erhalten. Snippets sind standardmäßig deaktiviert. Erlauben Sie nur vertrauenswürdige Namen. Tags in eingesetzten Werten bleiben Text.

```php
'redirect_trusted_origins' => ['https://example.com'],
'redirect_skip_prefixes' => ['partner/return'],
'redirect_preserve_prefixes' => ['catalog/feed'],
'force_lowercase' => false,
'template_snippet_allowlist' => [],
```

| Konfiguration | PHP |
| --- | --- |
| Google Tag Manager / GA4 | `gtm_container_id` / `ga4_measurement_id` |
| WWW | `manage_www` (0, 1, 2) |
| `noindex` | `noindex_get` |
| `canonical` | `paginates_get` (`page`) |
| Weiterleitungen | `redirects_enabled` |
| `sitemap.xml` | `generate_sitemap` |
| sCommerce | `product_attribute_aliases` |
| Meta | `meta_tags_mode` (`replace` / `fill`) |

## Ressourcen

- `resource_id`, `resource_type` (`document` / `product` / `article`), `domain_key`
- `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`
- `robots` — `index,follow` / `noindex,follow` / `noindex,nofollow`
- `exclude_from_sitemap`, `priority` (0.0–1.0), `changefreq` (`always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly`, `never`)
- sArticles 2.x — `seo.meta_title` / `seo.uk.meta_title` (sLang)

## Ereignisse

- `evolution.OnLoadSettings` → `RedirectGuard`
- `evolution.OnPageNotFound` → `s_redirects`, sMultisite
- `evolution.OnWebPagePrerender` → `sSeo::headInjection()`
- `evolution.OnRenderSeoFields`, `evolution.OnDocFormRender`, `evolution.OnDocFormSave`
- `evolution.sArticlesAfterContentSave`, `evolution.sCommerceAfterProductContentSave`
- `sSeo.FieldsRender` → `resource_id`, `resource_type`, `lang`, `domain_key`, `fields`

Livewire sendet das jeweilige Ereignis nach erfolgreichem Speichern. Bei robots.txt sendet es zusätzlich `evo-ui:form.saved` mit dem Wert `sseo.robots` für `preset`.

- `robots.txt` → `sSeo.RobotsSaved`
- Meta-Vorlagen → `sSeo.TemplatesSaved`
