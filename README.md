# sSeo for Evolution CMS
![sSeo manager module](https://github.com/user-attachments/assets/2d0eb57e-109f-4ea4-82e0-3c73b95b97e4)
[![Latest Stable Version](https://img.shields.io/packagist/v/seiger/sSeo?label=version)](https://packagist.org/packages/seiger/sseo)
[![CMS Evolution](https://img.shields.io/badge/CMS-Evolution-brightgreen.svg)](https://github.com/evolution-cms/evolution)
[![PHP: 8.4, 8.5 and 8.6](https://img.shields.io/badge/PHP-8.4_%7C_8.5_%7C_8.6-777BB4?logo=php&logoColor=white)](#compatibility)
[![License](https://img.shields.io/packagist/l/seiger/sseo)](https://packagist.org/packages/seiger/sseo)
[![Issues](https://img.shields.io/github/issues/Seiger/sseo)](https://github.com/Seiger/sseo/issues)
[![Stars](https://img.shields.io/packagist/stars/Seiger/sseo)](https://packagist.org/packages/seiger/sseo)
[![Total Downloads](https://img.shields.io/packagist/dt/seiger/sseo)](https://packagist.org/packages/seiger/sseo)
![Made in Ukraine](https://img.shields.io/badge/made_in-Ukraine-ffd700.svg?labelColor=0057b7)

# Welcome to sSeo!

Elevate your website's visibility and performance on search engines with **sSeo**,
a robust SEO tools package meticulously crafted for Evolution CMS and Blade templates.
Designed to empower website administrators and developers, this feature-rich plugin is
your go-to solution for comprehensive SEO optimization.

Unleash the full potential of your website's SEO strategy with **sSeo**.
Whether you are fine-tuning existing content or embarking on new web projects,
this plugin provides the tools you need for a competitive edge in the digital landscape.

## Features

- [x] Integration with:
  - [x] Evolution CMS Resources.
  - [x] **[sLang](https://github.com/Seiger/sLang)** Seo fields in each lang tab.
  - [x] **[sCommerce](https://github.com/Seiger/sCommerce)** Products.
  - [x] **[sArticles](https://github.com/Seiger/sArticles)** Publications.
  - [x] **[sMultisite](https://github.com/Seiger/sMultisite)** robots.txt and sitemap.xml.
  - [x] **[sApi](https://github.com/Seiger/sApi)** Exclude API routes.
- [x] Custom SEO Title, Description and Keywords.
- [x] SEO Meta Templates Title, Description and Keywords **(pro)**.
- [x] Canonical URL Implementation.
- [x] Automatic META Tags Generation.
- [x] XML Sitemap Generation.
- [x] Include or exclude documents from xml sitemap.
- [x] On page Robots index/follow settings.
- [x] Noindex for Pagination and Custom $_GET Parameters.
- [x] 301, 302 and 307 redirects for Resolving 404 Errors.
- [x] HTTP(S) and WWW Redirects.
- [x] Manage robots.txt file via Admin Panel.
- [ ] Open Graph Protocol Integration.
- [x] Dashboard and Reporting.
- [ ] Social Media Integration Metrics.
- [ ] AI-Powered SEO Recommendations.
- [ ] Featured Snippets Optimization.
- [ ] Local Business Schema Markup.
- [ ] SEO Health Check
- [ ] Rich Snippets (Schema Markup) Support
- [ ] Performance Optimization Recommendations
- [ ] Real-time SEO Analytics
- [ ] Floating frontend SEO panel for managers/admins only

## Compatibility

- Evolution CMS **^3.5** and Evo UI **^1.3**
- PHP **^8.4** (8.4, 8.5 and 8.6)
- Composer **2.2+**
- One of: **MySQL 8.0+** / **MariaDB 10.5+** / **PostgreSQL 10+** / **SQLite 3.25+**

## Documentation

Localized documentation lives in `docs/`:

- [English](docs/en/README.md)
- [Ukrainian](docs/uk/README.md)
- [Polish](docs/pl/README.md)
- [German](docs/de/README.md)
- [French](docs/fr/README.md)

The [user guide](docs/en/user-guide.md) covers the manager. The [developer guide](docs/en/developer-guide.md) covers installation, the API and testing. See the [reference](docs/en/reference.md) for permissions, settings and events.

[Public documentation](https://seiger.github.io/sSeo/) · [1.x archive](https://seiger.github.io/sSeo/1.x/)

## Manager access in 2.x

Run `php artisan migrate` from `core/` after upgrading. A single migration registers the four manager permissions and grants new ones to administrator role 1. Existing grants and revocations are preserved. Other manager roles need `access_permissions` and the relevant permission below.

| Editor | Permission |
| --- | --- |
| Settings and analytics | `sseo.manage_settings` |
| Redirects | `sseo.manage_redirects` |
| Meta templates | `sseo.manage_templates` and `sseo_pro` enabled |
| robots.txt | `sseo.manage_files` |

Document, product and article SEO fields follow the permissions of the resource being edited. The global editor permissions do not grant resource access.

The Evo UI form and Livewire editors use the manager session CSRF token. Reload open editors after an upgrade. Settings and meta templates check only the fields you changed. If a save conflicts, copy your edits before reloading and compare with the current values. Each robots.txt file is replaced atomically. A later I/O failure can leave earlier files saved.

SEO template snippets are disabled by default. Add only trusted snippet names to `template_snippet_allowlist` in `core/custom/config/seiger/settings/sSeo.php`. Both this list and `redirect_trusted_origins` are managed in the configuration file.

## Resource SEO and sArticles

Documents and products use the shared manager fields. With sLang, each translation has its own values. The editor selects the document or article site from its parent tree. Products use the selected storefront. For each language, the editor and frontend first read that site's row, then the shared `default` row. The default language can also read a legacy `base` row. Saving shared values on another site creates or updates that site's own row.

sArticles 2.x adds an SEO tab to its Evo UI modal on single-language sites. With sLang, each language tab has its own SEO section. Livewire uses `seo.meta_title` or `seo.uk.meta_title`, for example. Only editable fields enter the modal state. The server checks edit permissions and validates all submitted languages before writing any SEO rows.

Extensions can listen to `sSeo.FieldsRender` to add HTML below the meta description in the document and product forms. Each listener receives `resource_id`, `resource_type`, `lang`, `domain_key` and `fields` with the current title, description, keywords, canonical URL and robots directive. Escape dynamic values before returning HTML. A listener that throws is logged and skipped.

After a successful save, Livewire dispatches `sSeo.RobotsSaved` for robots.txt or `sSeo.TemplatesSaved` for meta templates. The robots editor also dispatches `evo-ui:form.saved` with the `sseo.robots` preset. Use these exact, case-sensitive event names in browser listeners.

## Redirects and canonical URLs

Register the site host in `valid_hostnames` or enable its domain in sMultisite. To specify the allowed origins yourself, set `redirect_trusted_origins` in `core/custom/config/seiger/settings/sSeo.php` to a list such as `['https://example.com']`. A nonempty list replaces the CMS and sMultisite host lists. Without a matching origin, sSeo skips automatic redirects and omits automatic and relative canonical URLs. A valid explicit absolute HTTP or HTTPS canonical can still be used.

Automatic redirects apply to GET and HEAD requests. Registered custom routes and `payment-callback` keep their original paths and query strings. You can adjust this behavior in the same settings file.

- `redirect_skip_prefixes` skips automatic redirects entirely for matching paths, including protocol and WWW changes.
- `redirect_preserve_prefixes` allows protocol and WWW changes while preserving the path and query string.
- `force_lowercase` defaults to `false`. Set it to `true` only if you want sSeo to correct the case of CMS aliases when it can verify a public lowercase destination.

Both prefix lists use paths relative to the site root, for example `['partner/return']`. For paginated pages, the canonical URL keeps the page path or the page number above 1 and drops unrelated query parameters.

## Testing

Run from a source checkout with PHP 8.4+, PDO SQLite and Composer.

```console
composer install
composer test
```

The package checks its manager views and runs PHPUnit against local dependencies. The integration tests register the routes and run the migration and rollback in memory. No Evolution CMS site or external database is required.

CI also runs PHPUnit on PHP 8.4, 8.5 and 8.6 with the Evolution 3.5.12 and 3.6.x dependency profiles. To use a prepared core with Evo UI 1.3 and Livewire, set `PACKAGE_AUTOLOAD` to its absolute `core/vendor/autoload.php` path and run PHPUnit 11.5 with `-c phpunit.xml.dist`. CI uses the standalone PHPUnit PHAR to keep the two dependency trees separate.

## Installation

From the site root, install a compatible 2.x release. Back up the database and custom settings before upgrading.

```console
cd core
php artisan package:installrequire seiger/sseo "^2.0"
php artisan vendor:publish --provider="Seiger\sSeo\sSeoServiceProvider"
php artisan migrate
```
