<?php

namespace Seiger\sSeo\Tests\Fixtures\SitemapDates;

use EvolutionCMS\Core;

/** Supply generator rows and settings without optional packages, database or CMS startup. @since 1.4.0 */
final class Context
{
    public static ?Core $core = null;
    public static array $rows = [];
}

/** Retain query shapes while supplying controlled raw source rows. @since 1.4.0 */
abstract class Query
{
    protected const KIND = '';
    /** Start an inert joined query. @since 1.4.0 */
    public static function leftJoin(mixed ...$args): static { return new static(); }
    /** Start an inert product/article projection. @since 1.4.0 */
    public static function select(mixed ...$args): static { return new static(); }
    /** Return only the selected type's paged fixture rows; closures never dispatch database work. @since 1.4.0 */
    public function __call(string $method, array $args): mixed
    {
        if ($method === 'lazy') { return Context::$rows[static::KIND] ?? []; }
        if (in_array($method, ['where', 'whereIn', 'wherePublished', 'whereDeleted', 'whereHas', 'active', 'orderBy'], true)) { return $this; }
        throw new \LogicException('Unexpected date fixture query: ' . $method);
    }
}
/** Feed document source dates to the actual generator. @since 1.4.0 */
final class Documents extends Query { protected const KIND = 'document'; }
/** Feed product source dates to the actual generator. @since 1.4.0 */
final class Products extends Query { protected const KIND = 'product'; }
/** Feed article source dates to the actual generator. @since 1.4.0 */
final class Articles extends Query { protected const KIND = 'article'; }

/** Supply one owning site, keeping every output in the test's storage directory. @since 1.4.0 */
final class Sites
{
    /** Match the server-selected resource tree without querying a site registry. @since 1.4.0 */
    public static function whereResource(int $id): self { return new self(); }
    /** Preserve the owning active-site query. @since 1.4.0 */
    public function whereActive(int $active): self { return $this; }
    /** Return a fixed safe site key/resource/domain. @since 1.4.0 */
    public function first(): object { return (object)['key' => 'alpha', 'resource' => 42, 'site_start' => 1, 'domain' => 'example.test']; }
}
/** Keep the fixture origin unchanged without loading sMultisite. @since 1.4.0 */
final class Origin
{
    /** Never dispatch or fetch the supplied fixture URL. @since 1.4.0 */
    public static function scheme(string $url): string { return $url; }
}
/** Return only the constructor-free supplied Core double. @since 1.4.0 */
function evo(): Core { return Context::$core; }
/** Return unchanged output budgets; no configuration service starts. @since 1.4.0 */
function config(string $key, mixed $default = null): mixed { return $default; }
/** Resolve deterministic document links without routing or HTTP. @since 1.4.0 */
function url(mixed $id): string { return 'https://example.test/item-' . $id; }
