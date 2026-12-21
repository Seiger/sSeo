<?php

namespace Seiger\sSeo\Tests\Fixtures\Streaming;

use EvolutionCMS\Core;
use Illuminate\Database\Eloquent\Model;

/** Bind only a constructor-free Core double and explicit limits for paged SQL tests. @since 1.4.0 */
final class Context
{
    public static ?Core $core = null;
    public static mixed $limits = [];
    public static mixed $splitLimits = [];
    public static array $origins = ['https://example.test'];
    public static array $diagnostics = [];
    public static string $linkRule = 'root';
}

/** Real Eloquent model with only the publication scope needed by optional producer queries. @since 1.4.0 */
abstract class Resource extends Model
{
    public $timestamps = false;
    /** Use an actual SQL predicate without loading an optional package or CMS service. @since 1.4.0 */
    public function scopeActive($query) { return $query->where($this->getTable() . '.published', 1); }
}
/** Read a real disposable document table with native joined pagination. @since 1.4.0 */
final class Documents extends Resource { protected $table = 'site_content'; }
/** Read real product rows and the owning category membership relation. @since 1.4.0 */
final class Products extends Resource
{
    protected $table = 's_products';
    /** Match sCommerce's primary scope on the category pivot. @since 1.4.0 */
    public function categories()
    {
        return $this->belongsToMany(Categories::class, 'product_categories', 'product', 'category')
            ->withPivot('scope')->where('deleted', 0);
    }

    /** Reveal which category the generator selected without issuing a lookup from this accessor. @since 1.4.0 */
    public function getLinkAttribute($key = ''): string
    {
        return is_int($key) ? '/category-' . $key . $this->attributes['link'] : (string)$key;
    }
}
/** A category has a document ID and may be deleted. @since 1.4.0 */
final class Categories extends Resource { protected $table = 'site_content'; }
/** Read real article rows with the owning parent's membership predicate. @since 1.4.0 */
final class Articles extends Resource { protected $table = 's_articles'; }
/** Supply a fixed site without reading a registry or invoking the application. @since 1.4.0 */
final class Sites
{
    /** Select the controlled owning root. @since 1.4.0 */
    public static function whereResource(int $root): self { return new self(); }
    /** Retain the active-site call contract. @since 1.4.0 */
    public function whereActive(int $active): self { return $this; }
    /** Keep every generated file under the test's private storage root. @since 1.4.0 */
    public function first(): object { return (object)['key' => 'alpha', 'resource' => 42, 'site_start' => 999999, 'domain' => 'example.test']; }
}
/** Keep both languages visible across the joined page boundary. @since 1.4.0 */
final class Languages
{
    /** The default language uses the configured site origin without an extra prefix. @since 1.4.0 */
    public static function langDefault(): string { return 'uk'; }
}
/** Supply a trusted fixture origin; no URL is fetched. @since 1.4.0 */
final class Origin
{
    /** Keep origin composition within the test. @since 1.4.0 */
    public static function scheme(string $url): string { return $url; }
}
/** Return only an inert Core double. @since 1.4.0 */
function evo(): Core { return Context::$core; }
/** Return only server-supplied test output limits. @since 1.4.0 */
function config(string $key, mixed $default = null): mixed
{
    return match ($key) {
        'seiger.settings.sCommerce.product.link_rule' => Context::$linkRule,
        'seiger.settings.sCommerce.basic.catalog_root' => 76,
        'seiger.settings.sCommerce.basic.catalog_rootalpha' => 77,
        'seiger.settings.sSeo.sitemap_write_limits' => Context::$limits,
        'seiger.settings.sSeo.sitemap_split_limits' => Context::$splitLimits,
        'seiger.settings.sSeo.redirect_trusted_origins' => Context::$origins,
        default => $default,
    };
}
/** Resolve document URLs as literal strings without routing/HTTP. @since 1.4.0 */
function url(mixed $id): string { return 'https://example.test/document-' . $id; }
/** Retain expected publication diagnostics for isolated assertions. @since 1.4.0 */
function error_log(string $message): bool { Context::$diagnostics[] = $message; return true; }
