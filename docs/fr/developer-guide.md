---
sidebar_position: 3
---

# Guide de développement

[Documentation de sSeo](README.md) · [Guide utilisateur](user-guide.md) · [Référence](reference.md)

## Installation

Installez une version 2.x compatible depuis `core/`. Sauvegardez les paramètres et la base de données avant la mise à jour. La migration accorde les nouveaux droits au rôle Administrator d’ID 1. Rouvrez ensuite les formulaires.

```console
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```

Pour une installation locale avec Extras, utilisez la commande prévue par votre environnement.

```console
php artisan extras extras "sSeo"
```

## Evo UI · Livewire

- `Seiger\sSeo\sSeoServiceProvider` → `config/module/tabs.php`
- `Seiger\sSeo\Livewire\ModulePanel` → `config/settings/form.php`, `config/analytics/form.php`
- `src/Tables/RedirectsTableData.php` → `config/redirects/table.php`
- `src/Livewire/RobotsEditor.php` → `robots.txt`
- `src/Livewire/MetaTemplatesEditor.php` → `system_settings`

## Intégrations

sLang · sArticles 2.x · sCommerce · sMultisite · sApi

Les formulaires des documents et produits existants appellent `sSeo.FieldsRender` sous la description. Échappez les valeurs HTML dynamiques. Avant d’appeler `updateSeoFields`, vérifiez le droit de modifier la ressource dans votre propre gestionnaire d’enregistrement.

```php
use Illuminate\Support\Facades\Event;

Event::listen('sSeo.FieldsRender', static function (array $context): string {
    return '<small>' . e($context['fields']['meta_title'] ?? '') . '</small>';
});
```

## PHP API

Pour sMultisite, passez un identifiant de document positif. La génération dépend de `generate_sitemap`. Les redirections automatiques ignorent `api` et le préfixe sApi `SAPI_BASE_PATH`.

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

Lancez les commandes à la racine du paquet avec Composer et PDO SQLite. La vérification de la documentation seule nécessite uniquement PHP.

```console
php scripts/docs-check.php
composer install
composer test
php vendor/bin/phpunit --testsuite Integration
```
