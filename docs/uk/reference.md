---
sidebar_position: 4
---

# Довідник

[Документація sSeo](README.md) · [Посібник користувача](user-guide.md) · [Посібник розробника](developer-guide.md)

## Доступ

Для входу потрібна сесія менеджера й право `access_permissions`. Для SEO конкретного ресурсу потрібне право редагування цього ресурсу. Глобальні права діють для всіх сайтів.

| sSeo | Evolution CMS |
| --- | --- |
| Налаштування й аналітика | `sseo.manage_settings` |
| Редіректи | `sseo.manage_redirects` |
| `robots.txt` | `sseo.manage_files` |
| Меташаблони (PRO) | `sseo.manage_templates` + `sseo_pro` |

## Параметри

`config/sSeoSettings.php` → `core/custom/config/seiger/settings/sSeo.php`

Непорожній `redirect_trusted_origins` замінює список із `valid_hostnames` і sMultisite. Автоматичні редіректи для GET і HEAD та автоматичний canonical потребують довіреного джерела. Явно заданий абсолютний canonical може вести на інший домен HTTP(S).

Шляхи з `redirect_skip_prefixes` пропускають автоматичні редіректи. Для `redirect_preserve_prefixes` шлях і рядок запиту зберігаються навіть за зміни протоколу або WWW. Сніпети вимкнені за замовчуванням. Дозволяйте лише довірені імена. Теги в підставлених значеннях залишаються текстом.

```php
'redirect_trusted_origins' => ['https://example.com'],
'redirect_skip_prefixes' => ['partner/return'],
'redirect_preserve_prefixes' => ['catalog/feed'],
'force_lowercase' => false,
'template_snippet_allowlist' => [],
```

| Конфігурація | PHP |
| --- | --- |
| Google Tag Manager / GA4 | `gtm_container_id` / `ga4_measurement_id` |
| WWW | `manage_www` (0, 1, 2) |
| `noindex` | `noindex_get` |
| `canonical` | `paginates_get` (`page`) |
| Редіректи | `redirects_enabled` |
| `sitemap.xml` | `generate_sitemap` |
| sCommerce | `product_attribute_aliases` |
| Meta | `meta_tags_mode` (`replace` / `fill`) |

## Ресурси

- `resource_id`, `resource_type` (`document` / `product` / `article`), `domain_key`
- `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`
- `robots` — `index,follow` / `noindex,follow` / `noindex,nofollow`
- `exclude_from_sitemap`, `priority` (0.0–1.0), `changefreq` (`always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly`, `never`)
- sArticles 2.x — `seo.meta_title` / `seo.uk.meta_title` (sLang)

## Події

- `evolution.OnLoadSettings` → `RedirectGuard`
- `evolution.OnPageNotFound` → `s_redirects`, sMultisite
- `evolution.OnWebPagePrerender` → `sSeo::headInjection()`
- `evolution.OnRenderSeoFields`, `evolution.OnDocFormRender`, `evolution.OnDocFormSave`
- `evolution.sArticlesAfterContentSave`, `evolution.sCommerceAfterProductContentSave`
- `sSeo.FieldsRender` → `resource_id`, `resource_type`, `lang`, `domain_key`, `fields`

Після успішного запису Livewire надсилає відповідну подію. Для robots.txt він також надсилає `evo-ui:form.saved` із параметром `preset`, що дорівнює `sseo.robots`.

- `robots.txt` → `sSeo.RobotsSaved`
- Меташаблони → `sSeo.TemplatesSaved`
