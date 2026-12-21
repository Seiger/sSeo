<?php

namespace Seiger\sSeo\Support;

use RuntimeException;
use Seiger\sSeo\Workers\SitemapWorker;
use Seiger\sTask\Contracts\TaskInterface;
use Seiger\sTask\Facades\sTask;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Models\sWorker;
use Seiger\sTask\Workers\BaseWorker;
use Throwable;

/**
 * Submit automatic sitemap rebuilds to an optional, recently invoked sTask runner.
 *
 * The short storage lock covers registration and duplicate checks only. An edit made
 * after a job was claimed needs one more pass, even if sTask still considers it active.
 *
 * @since 1.4.0
 */
final class SitemapQueue
{
    public const IDENTIFIER = 'sseo.sitemap';

    /**
     * Return true only when a queued job covers this save. Never reactivate a disabled worker.
     *
     * @param int|null $root Null for the main sitemap, otherwise the owning multisite root.
     * @since 1.4.0
     */
    public function enqueue(?int $root): bool
    {
        try {
            if (!class_exists(sTask::class) || !class_exists(\Seiger\sTask\sTask::class)
                || !interface_exists(TaskInterface::class) || !class_exists(BaseWorker::class)
                || !class_exists(sWorker::class) || !class_exists(sTaskModel::class)
                || !method_exists(\Seiger\sTask\sTask::class, 'heartbeat') || !sTask::heartbeat()
                || !class_exists(SitemapWorker::class)) {
                return false;
            }

            return self::locked(static function ($file) use ($root): bool {
                $worker = sWorker::firstOrCreate(['identifier' => self::IDENTIFIER], [
                    'scope' => 'sseo', 'class' => SitemapWorker::class, 'active' => true,
                    'position' => 0, 'settings' => [], 'hidden' => 0,
                ]);
                if (!$worker->active || $worker->class !== SitemapWorker::class) {
                    return false;
                }
                if ($root === null) {
                    $base = self::base(evo()->getConfig('site_url'));
                    if (stream_get_contents($file) !== $base) {
                        if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $base) !== strlen($base) || !fflush($file)) {
                            throw new RuntimeException('Cannot retain the sitemap base URL.');
                        }
                    }
                }

                $meta = ['root' => $root];
                $active = sTaskModel::query()->where('identifier', self::IDENTIFIER)
                    ->where('action', 'generate')->whereIn('status', sTaskModel::activeStatuses())
                    ->orderByDesc('id')->get(['id', 'status', 'meta']);
                foreach ($active as $task) {
                    if (!is_array($task->meta) || !array_key_exists('root', $task->meta) || $task->meta['root'] !== $root) {
                        continue;
                    }
                    if ($task->isPending()) {
                        return true;
                    }
                    // sTask deduplicates running tasks too. Distinguish one pending successor.
                    $meta['after'] ??= (int)$task->getKey();
                }
                sTask::create(self::IDENTIFIER, 'generate', $meta);
                return true;
            });
        } catch (Throwable $error) {
            error_log('sSeo could not queue a sitemap, generating synchronously (' . $error::class . ').');
            return false;
        }
    }

    /**
     * Recover the manager's public URL instead of CLI localhost. Task input cannot set a host.
     *
     * @since 1.4.0
     */
    public static function siteUrl(): string
    {
        return self::locked(static fn ($file): string => self::base(stream_get_contents($file)));
    }

    /**
     * Validate the installation path and respect configured origins on both sides of the queue.
     *
     * @since 1.4.0
     */
    private static function base(mixed $url): string
    {
        $origins = TrustedOrigin::configured(evo()->getConfig(...), config('seiger.settings.sSeo.redirect_trusted_origins', []));
        $base = $origins === [] ? SitemapParts::base($url)
            : SitemapParts::registeredBase($url, $origins, (int)config('seiger.settings.sSeo.manage_www', 0));
        return $base ?? throw new RuntimeException('Invalid public sitemap URL.');
    }

    /**
     * Serialize short queue operations on the same shared storage as the runner heartbeat.
     * The main site's public URL survives the document cache reset following a manager save.
     *
     * @param callable(resource): (bool|string) $action
     * @since 1.4.0
     */
    private static function locked(callable $action): bool|string
    {
        $dir = storage_path('sseo');
        (new DirectoryPolicy())->ensure($dir, evo()->getConfig('new_folder_permissions', '0755'));
        $path = $dir . '/sitemap.queue';
        $file = is_link($dir) || is_link($path) ? false : @fopen($path, 'c+b');
        if (!$file) {
            throw new RuntimeException('Cannot open the sitemap queue lock.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock the sitemap queue.');
            }
            return $action($file);
        } finally {
            fclose($file);
        }
    }
}
