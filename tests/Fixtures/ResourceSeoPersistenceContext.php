<?php

namespace Seiger\sSeo\Tests\Fixtures\ResourcePayload;

use EvolutionCMS\Core;
use Illuminate\Database\Eloquent\Model;

/** Bind explicit local configuration and optional models without CMS/package bootstrap. @since 1.4.0 */
final class Context
{
    public static ?Core $core = null;
    public static array $languages = ['uk', 'en'];
    public static string $default = 'uk';
}

/** Read active site records from the owned SQLite connection only. @since 1.4.0 */
class Sites extends Model
{
    protected $table = 's_multisite';
    public $timestamps = false;
}

/** Read the article's parent without loading the optional article package. @since 1.4.0 */
class Articles extends Model
{
    protected $table = 's_articles';
    public $timestamps = false;
}

/** Supply the actual optional language adapter's return shape, never request values. @since 1.4.0 */
final class Languages
{
    /** @return array Configured language keys. @since 1.4.0 */
    public static function langConfig(): array { return Context::$languages; }
    /** @return string Configured default language. @since 1.4.0 */
    public static function langDefault(): string { return Context::$default; }
}

/** Return a constructor-free manager config double. @since 1.4.0 */
function evo(): Core { return Context::$core; }

/** Keep validation responses local without constructing a translator or application. @since 1.4.0 */
function trans(string $key): string { return $key; }
