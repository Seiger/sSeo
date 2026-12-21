<?php

namespace Seiger\sSeo\Tests\Fixtures\Queue {
    use Illuminate\Database\Eloquent\Model;
    use RuntimeException;

    /** Replace only CMS settings and final publication in one isolated test process. @since 1.4.0 */
    final class Context
    {
        public static self $cms;
        public static bool $enabled = true;
        public static bool $heartbeat = true;
        public static bool $fail = false;
        public static array $published = [];
        public array $settings = ['site_url' => 'https://shop.test/evo/', 'valid_hostnames' => 'shop.test', 'server_protocol' => 'https'];

        /** Expose settings without booting a CMS or relying on the CLI host. @since 1.4.0 */
        public function getConfig($name, $default = null) { return $this->settings[$name] ?? $default; }
        /** Record temporary worker overrides for restoration checks. @since 1.4.0 */
        public function setConfig($name, $value): void { $this->settings[$name] = $value; }
        /** Map two documents to the same site and the others to the default domain. @since 1.4.0 */
        public function getParentIds($id): array { return $id <= 20 ? [5, 42] : []; }
        /** Provide the automatic generation switch without a service container. @since 1.4.0 */
        public static function config($name, $default) { return $name === 'seiger.settings.sSeo.generate_sitemap' ? self::$enabled : $default; }
    }

    /** Observe publication without touching a live sitemap. @since 1.4.0 */
    final class Publisher
    {
        /** Simulate a checked write failure or capture the CLI public base. @since 1.4.0 */
        public function generateSitemap(): void
        {
            if (Context::$fail) { throw new RuntimeException('publication failed'); }
            Context::$published[] = Context::$cms->getConfig('site_url');
        }
        /** Record the root resolved by the manager, never a task-provided path. @since 1.4.0 */
        public function generateMultisiteSitemap(int $root): void { Context::$published[] = $root; }
    }

    /** Stand in for the optional runner contract during worker discovery. @since 1.4.0 */
    interface Contract {}
    /** Record completion exactly where the real BaseWorker updates progress. @since 1.4.0 */
    class Worker implements Contract
    {
        /** Persist terminal state only after successful dispatch. @since 1.4.0 */
        protected function markFinished(Task $task): void { $task->status = 80; $task->save(); }
    }
    /** Exercise firstOrCreate and disabled registrations with SQLite. @since 1.4.0 */
    final class Registry extends Model
    {
        protected $table = 'workers';
        protected $guarded = [];
        protected $casts = ['settings' => 'array'];
        public $timestamps = false;
    }
    /** Persist JSON metadata and simulate sTask's queued and running status values. @since 1.4.0 */
    final class Task extends Model
    {
        protected $table = 'tasks';
        protected $guarded = [];
        protected $casts = ['meta' => 'array'];
        public $timestamps = false;

        /** Include claimed jobs when checking duplicates. @since 1.4.0 */
        public static function activeStatuses(): array { return [10, 30, 50]; }
        /** Only unclaimed work can safely cover a later edit. @since 1.4.0 */
        public function isPending(): bool { return $this->status === 10; }
    }
    /** Mirror active-task metadata matching without a hard sTask test dependency. @since 1.4.0 */
    final class Runner
    {
        /** Simulate a stopped scheduler. @since 1.4.0 */
        public static function heartbeat(): bool { return Context::$heartbeat; }
        /** Deduplicate exact active descriptors as the facade does. @since 1.4.0 */
        public static function create(string $identifier, string $action, array $meta): Task
        {
            return Task::whereIn('status', Task::activeStatuses())->get()->first(fn ($task) => $task->meta === $meta)
                ?? Task::create(compact('identifier', 'action', 'meta') + ['status' => 10]);
        }
    }
}

namespace Seiger\sSeo {
    use Seiger\sSeo\Tests\Fixtures\Queue\Context;
    /** Resolve the same isolated CMS double as the wrapper. @since 1.4.0 */
    function evo(): Context { return Context::$cms; }
    /** Expose the runner switch without global application state. @since 1.4.0 */
    function config($name, $default = null) { return Context::config($name, $default); }
}
namespace Seiger\sSeo\Support {
    use Seiger\sSeo\Tests\Fixtures\Queue\Context;
    /** Resolve the same isolated CMS double as the wrapper. @since 1.4.0 */
    function evo(): Context { return Context::$cms; }
    /** Expose the runner switch without global application state. @since 1.4.0 */
    function config($name, $default = null) { return Context::config($name, $default); }
    /** Confine the queue marker to the private test directory. @since 1.4.0 */
    function storage_path($name): string { return EVO_STORAGE_PATH . $name; }
    /** Suppress the expected log when testing a missing queue table. @since 1.4.0 */
    function error_log($message): bool { return true; }
}
namespace Seiger\sSeo\Workers {
    use Seiger\sSeo\Tests\Fixtures\Queue\Context;
    /** Resolve the same isolated CMS double as the wrapper. @since 1.4.0 */
    function evo(): Context { return Context::$cms; }
    /** Expose the runner switch without global application state. @since 1.4.0 */
    function config($name, $default = null) { return Context::config($name, $default); }
}
