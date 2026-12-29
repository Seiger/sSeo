---
sidebar_position: 3
---

# Посібник розробника

[Документація sSeo](README.md) · [Посібник користувача](user-guide.md) · [Довідник](reference.md)

## Встановлення

У каталозі `core/` встановіть сумісний випуск 2.x. Перед оновленням збережіть копію налаштувань і бази даних. Міграція призначає нові права ролі Administrator з ID 1. Після оновлення відкрийте форми заново.

```console
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```

Для інтеграції через Extras використовуйте команду вашого локального середовища.

```console
php artisan extras extras "sSeo"
```

## Evo UI · Livewire

- `Seiger\sSeo\sSeoServiceProvider` → `config/module/tabs.php`
- `Seiger\sSeo\Livewire\ModulePanel` → `config/settings/form.php`, `config/analytics/form.php`
- `src/Tables/RedirectsTableData.php` → `config/redirects/table.php`
- `src/Livewire/RobotsEditor.php` → `robots.txt`
- `src/Livewire/MetaTemplatesEditor.php` → `system_settings`

## Інтеграції

sLang · sArticles 2.x · sCommerce · sMultisite · sApi

Редактор документів і товарів викликає `sSeo.FieldsRender` під описом наявного ресурсу. Екрануйте динамічні значення HTML. Власний обробник запису має перевірити право редагування ресурсу перед викликом `updateSeoFields`.

```php
use Illuminate\Support\Facades\Event;

Event::listen('sSeo.FieldsRender', static function (array $context): string {
    return '<small>' . e($context['fields']['meta_title'] ?? '') . '</small>';
});
```

## PHP API

Для sMultisite передайте додатний ID документа. Генерація залежить від `generate_sitemap`. Для API автоматичні редіректи пропускають префікси `api` та `SAPI_BASE_PATH` пакета sApi.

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

## Перевірка

Запускайте з кореня пакета з Composer і PDO SQLite. Для перевірки самої документації достатньо PHP.

```console
php scripts/docs-check.php
composer install
composer test
php vendor/bin/phpunit --testsuite Integration
```
