---
sidebar_position: 4
---

# Référence

[Documentation de sSeo](README.md) · [Guide utilisateur](user-guide.md) · [Guide de développement](developer-guide.md)

## Accès

Une session du gestionnaire et le droit `access_permissions` sont requis. La modification des champs SEO exige le droit de modifier la ressource. Les droits globaux couvrent tous les sites.

| sSeo | Evolution CMS |
| --- | --- |
| Paramètres et analyse | `sseo.manage_settings` |
| Redirections | `sseo.manage_redirects` |
| `robots.txt` | `sseo.manage_files` |
| Modèles de métadonnées (PRO) | `sseo.manage_templates` + `sseo_pro` |

## Paramètres

`config/sSeoSettings.php` → `core/custom/config/seiger/settings/sSeo.php`

Une liste `redirect_trusted_origins` non vide remplace celle de `valid_hostnames` et sMultisite. Les redirections automatiques GET et HEAD et les URL canoniques automatiques exigent une origine de confiance. Une URL canonique absolue explicite peut viser un autre domaine HTTP(S).

Les chemins de `redirect_skip_prefixes` échappent aux redirections automatiques. Pour `redirect_preserve_prefixes`, le chemin et les paramètres restent inchangés même si le protocole ou WWW change. Les snippets sont désactivés par défaut. Autorisez uniquement les noms de confiance. Les balises issues de valeurs substituées restent du texte.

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
| Redirections | `redirects_enabled` |
| `sitemap.xml` | `generate_sitemap` |
| sCommerce | `product_attribute_aliases` |
| Meta | `meta_tags_mode` (`replace` / `fill`) |

## Ressources

- `resource_id`, `resource_type` (`document` / `product` / `article`), `domain_key`
- `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`
- `robots` — `index,follow` / `noindex,follow` / `noindex,nofollow`
- `exclude_from_sitemap`, `priority` (0.0–1.0), `changefreq` (`always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly`, `never`)
- sArticles 2.x — `seo.meta_title` / `seo.uk.meta_title` (sLang)

## Événements

- `evolution.OnLoadSettings` → `RedirectGuard`
- `evolution.OnPageNotFound` → `s_redirects`, sMultisite
- `evolution.OnWebPagePrerender` → `sSeo::headInjection()`
- `evolution.OnRenderSeoFields`, `evolution.OnDocFormRender`, `evolution.OnDocFormSave`
- `evolution.sArticlesAfterContentSave`, `evolution.sCommerceAfterProductContentSave`
- `sSeo.FieldsRender` → `resource_id`, `resource_type`, `lang`, `domain_key`, `fields`

Livewire émet l’événement correspondant après un enregistrement réussi. Pour robots.txt, il émet aussi `evo-ui:form.saved` avec `preset` défini sur `sseo.robots`.

- `robots.txt` → `sSeo.RobotsSaved`
- Modèles de métadonnées → `sSeo.TemplatesSaved`
