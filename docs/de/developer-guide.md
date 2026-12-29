---
sidebar_position: 3
---

# Entwicklerhandbuch

[sSeo-Dokumentation](README.md) · [Benutzerhandbuch](user-guide.md) · [Referenz](reference.md)

## Installation

Installieren Sie eine kompatible Version von 2.x im Verzeichnis `core/`. Sichern Sie vor dem Update Einstellungen und Datenbank. Die Migration weist neue Rechte der Rolle Administrator mit ID 1 zu. Öffnen Sie die Formulare danach erneut.

```console
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```

Bei einer lokalen Extras-Installation verwenden Sie den Befehl Ihrer Umgebung.

```console
php artisan extras extras "sSeo"
```

## Evo UI · Livewire

- `Seiger\sSeo\sSeoServiceProvider` → `config/module/tabs.php`
- `Seiger\sSeo\Livewire\ModulePanel` → `config/settings/form.php`, `config/analytics/form.php`
- `src/Tables/RedirectsTableData.php` → `config/redirects/table.php`
- `src/Livewire/RobotsEditor.php` → `robots.txt`
- `src/Livewire/MetaTemplatesEditor.php` → `system_settings`

## Integrationen

sLang · sArticles 2.x · sCommerce · sMultisite · sApi

Dokument- und Produktformulare rufen `sSeo.FieldsRender` unter der Beschreibung vorhandener Ressourcen auf. Maskieren Sie dynamische HTML-Werte. Eigene Speicherfunktionen müssen vor `updateSeoFields` die Bearbeitungsrechte prüfen.

```php
use Illuminate\Support\Facades\Event;

Event::listen('sSeo.FieldsRender', static function (array $context): string {
    return '<small>' . e($context['fields']['meta_title'] ?? '') . '</small>';
});
```

## PHP API

Übergeben Sie bei sMultisite eine positive Dokument-ID. Die Erstellung hängt von `generate_sitemap` ab. Automatische Weiterleitungen überspringen `api` und das sApi-Präfix `SAPI_BASE_PATH`.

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

## Tests

Führen Sie die Befehle im Paketverzeichnis mit Composer und PDO SQLite aus. Die Dokumentationsprüfung allein benötigt nur PHP.

```console
php scripts/docs-check.php
composer install
composer test
php vendor/bin/phpunit --testsuite Integration
```
