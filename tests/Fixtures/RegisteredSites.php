<?php namespace Seiger\sMultisite\Models;

/** Process-local site registry for the optional sMultisite integration. @since 2.0.0 */
final class sMultisite
{
    public static array $keys = ['alpha', 'beta'];

    /** Reflect site additions and removals between Livewire requests. @since 2.0.0 */
    public static function all(): \Illuminate\Support\Collection
    {
        return collect(self::$keys)->map(static fn ($key) => (object) ['key' => $key, 'site_name' => ucfirst($key)]);
    }
}
