---
sidebar_position: 3
---

# Poradnik dla programistów

[Dokumentacja sSeo](README.md) · [Poradnik użytkownika](user-guide.md) · [Informator](reference.md)

## Instalacja

Zainstaluj zgodne wydanie 2.x w katalogu `core/`. Przed aktualizacją wykonaj kopię ustawień i bazy danych. Migracja nadaje nowe uprawnienia roli Administrator o ID 1. Po aktualizacji otwórz formularze ponownie.

```console
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```

W lokalnej instalacji Extras użyj polecenia obsługiwanego przez Twoje środowisko.

```console
php artisan extras extras "sSeo"
```

## Evo UI · Livewire

- `Seiger\sSeo\sSeoServiceProvider` → `config/module/tabs.php`
- `Seiger\sSeo\Livewire\ModulePanel` → `config/settings/form.php`, `config/analytics/form.php`
- `src/Tables/RedirectsTableData.php` → `config/redirects/table.php`
- `src/Livewire/RobotsEditor.php` → `robots.txt`
- `src/Livewire/MetaTemplatesEditor.php` → `system_settings`

## Integracje

sLang · sArticles 2.x · sCommerce · sMultisite · sApi

Formularze istniejących dokumentów i produktów wywołują `sSeo.FieldsRender` pod opisem. Koduj wartości dynamiczne w HTML. Własna funkcja zapisu musi sprawdzić uprawnienia do edycji zasobu przed wywołaniem `updateSeoFields`.

```php
use Illuminate\Support\Facades\Event;

Event::listen('sSeo.FieldsRender', static function (array $context): string {
    return '<small>' . e($context['fields']['meta_title'] ?? '') . '</small>';
});
```

## PHP API

W sMultisite podaj dodatni identyfikator dokumentu. Generowanie zależy od `generate_sitemap`. Automatyczne przekierowania pomijają `api` i prefiks sApi `SAPI_BASE_PATH`.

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

## Testy

Uruchom polecenia w katalogu pakietu z Composerem i PDO SQLite. Do samej kontroli dokumentacji wystarczy PHP.

```console
php scripts/docs-check.php
composer install
composer test
php vendor/bin/phpunit --testsuite Integration
```
