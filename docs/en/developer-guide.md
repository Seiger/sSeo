---
sidebar_position: 3
---

# Developer guide

[sSeo documentation](README.md) · [User guide](user-guide.md) · [Reference](reference.md)

## Installation

Install a compatible 2.x release from `core/`. Back up settings and the database before upgrading. The migration grants new permissions to Administrator role ID 1. Reopen forms after upgrading.

```console
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```

For a local Extras installation, use the command supported by your environment.

```console
php artisan extras extras "sSeo"
```

## Evo UI · Livewire

- `Seiger\sSeo\sSeoServiceProvider` → `config/module/tabs.php`
- `Seiger\sSeo\Livewire\ModulePanel` → `config/settings/form.php`, `config/analytics/form.php`
- `src/Tables/RedirectsTableData.php` → `config/redirects/table.php`
- `src/Livewire/RobotsEditor.php` → `robots.txt`
- `src/Livewire/MetaTemplatesEditor.php` → `system_settings`

## Integrations

sLang · sArticles 2.x · sCommerce · sMultisite · sApi

Document and product forms call `sSeo.FieldsRender` below the description for existing resources. Escape dynamic HTML values. Custom writers must check resource edit access before calling `updateSeoFields`.

```php
use Illuminate\Support\Facades\Event;

Event::listen('sSeo.FieldsRender', static function (array $context): string {
    return '<small>' . e($context['fields']['meta_title'] ?? '') . '</small>';
});
```

## PHP API

For sMultisite, pass a positive document ID. Generation depends on `generate_sitemap`. Automatic redirects skip `api` and the sApi prefix `SAPI_BASE_PATH`.

```php
use Seiger\sSeo\Facades\sSeo;

if (evo()->getConfig('check_sSeo', false)) {
    sSeo::generateSitemap((int) $resourceId);
}
```

- `sSeo::checkCanonical()`, `sSeo::checkRobots()`
- `sSeo::checkMetaTitle()`, `sSeo::checkMetaDescription()`, `sSeo::checkMetaKeywords()`
- `sSeo::resourceSeoFields($id, $type, $languages, $domainKey)`, `sSeo::updateSeoFields($data)`
- `config('seiger.settings.sSeo.generate_sitemap')`
- `Seiger\sSeo\Models\sSeoModel` → `s_seo`
- `Seiger\sSeo\Models\sRedirect` → `s_redirects`

## Testing

Run from the package root with Composer and PDO SQLite. The documentation check alone only requires PHP.

```console
php scripts/docs-check.php
composer install
composer test
php vendor/bin/phpunit --testsuite Integration
```
