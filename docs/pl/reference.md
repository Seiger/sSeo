---
sidebar_position: 4
---

# Informator

[Dokumentacja sSeo](README.md) · [Poradnik użytkownika](user-guide.md) · [Poradnik dla programistów](developer-guide.md)

## Dostęp

Wymagane są sesja w panelu i uprawnienie `access_permissions`. Zmiana pól SEO zasobu wymaga uprawnienia do jego edycji. Uprawnienia globalne dotyczą wszystkich witryn.

| sSeo | Evolution CMS |
| --- | --- |
| Ustawienia i analityka | `sseo.manage_settings` |
| Przekierowania | `sseo.manage_redirects` |
| `robots.txt` | `sseo.manage_files` |
| Szablony metadanych (PRO) | `sseo.manage_templates` + `sseo_pro` |

## Ustawienia

`config/sSeoSettings.php` → `core/custom/config/seiger/settings/sSeo.php`

Niepusta lista `redirect_trusted_origins` zastępuje listę z `valid_hostnames` i sMultisite. Automatyczne przekierowania GET i HEAD oraz automatyczne adresy kanoniczne wymagają zaufanego źródła. Jawnie podany pełny adres kanoniczny może wskazywać inną domenę HTTP(S).

Ścieżki z `redirect_skip_prefixes` pomijają automatyczne przekierowania. Dla `redirect_preserve_prefixes` ścieżka i parametry pozostają bez zmian przy zmianie protokołu lub WWW. Snippety są domyślnie wyłączone. Dopuszczaj tylko zaufane nazwy. Znaczniki w podstawionych wartościach pozostają tekstem.

```php
'redirect_trusted_origins' => ['https://example.com'],
'redirect_skip_prefixes' => ['partner/return'],
'redirect_preserve_prefixes' => ['catalog/feed'],
'force_lowercase' => false,
'template_snippet_allowlist' => [],
```

| Konfiguracja | PHP |
| --- | --- |
| Google Tag Manager / GA4 | `gtm_container_id` / `ga4_measurement_id` |
| WWW | `manage_www` (0, 1, 2) |
| `noindex` | `noindex_get` |
| `canonical` | `paginates_get` (`page`) |
| Przekierowania | `redirects_enabled` |
| `sitemap.xml` | `generate_sitemap` |
| sCommerce | `product_attribute_aliases` |
| Meta | `meta_tags_mode` (`replace` / `fill`) |

## Zasoby

- `resource_id`, `resource_type` (`document` / `product` / `article`), `domain_key`
- `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`
- `robots` — `index,follow` / `noindex,follow` / `noindex,nofollow`
- `exclude_from_sitemap`, `priority` (0.0–1.0), `changefreq` (`always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly`, `never`)
- sArticles 2.x — `seo.meta_title` / `seo.uk.meta_title` (sLang)

## Zdarzenia

- `evolution.OnLoadSettings` → `RedirectGuard`
- `evolution.OnPageNotFound` → `s_redirects`, sMultisite
- `evolution.OnWebPagePrerender` → `sSeo::headInjection()`
- `evolution.OnRenderSeoFields`, `evolution.OnDocFormRender`, `evolution.OnDocFormSave`
- `evolution.sArticlesAfterContentSave`, `evolution.sCommerceAfterProductContentSave`
- `sSeo.FieldsRender` → `resource_id`, `resource_type`, `lang`, `domain_key`, `fields`

Livewire wysyła odpowiednie zdarzenie po udanym zapisie. Dla robots.txt wysyła także `evo-ui:form.saved` z parametrem `preset` o wartości `sseo.robots`.

- `robots.txt` → `sSeo.RobotsSaved`
- Szablony metadanych → `sSeo.TemplatesSaved`
