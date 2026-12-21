<?php

namespace Seiger\sSeo\Workers;

use InvalidArgumentException;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SitemapQueue;
use Seiger\sTask\Contracts\TaskInterface;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Workers\BaseWorker;

// Discovery must also work in installations without the optional package.
if (!interface_exists(TaskInterface::class) || !class_exists(BaseWorker::class)) {
    return;
}

/**
 * Rebuild the current sitemap from persisted resources, never from submitted HTML.
 *
 * @since 1.4.0
 */
final class SitemapWorker extends BaseWorker
{
    /** Match the worker record registered by the save listener. @since 1.4.0 */
    public function identifier(): string { return SitemapQueue::IDENTIFIER; }

    /** Group this worker under sSeo in the manager. @since 1.4.0 */
    public function scope(): string { return 'sseo'; }

    /** Identify the worker in the task list. @since 1.4.0 */
    public function icon(): string { return 'sitemap'; }

    /** Localize the worker name in the manager's language. @since 1.4.0 */
    public function title(): string { return __('sSeo::global.sitemap_worker'); }

    /** Describe the output for the sTask manager. @since 1.4.0 */
    public function description(): string { return __('sSeo::global.sitemap_worker_description'); }

    /**
     * Run the publisher directly, without scheduling another task. Retire obsolete jobs
     * after configuration changes and let publication exceptions reach the sTask runner.
     *
     * @param array{root: int|null, after?: int} $options Only the root selects a destination.
     * @since 1.4.0
     */
    public function taskGenerate(sTaskModel $task, array $options = []): void
    {
        if (!array_key_exists('root', $options) || ($options['root'] !== null
            && (!is_int($options['root']) || $options['root'] < 0))) {
            throw new InvalidArgumentException('Invalid sitemap root.');
        }
        $root = $options['root'];
        if (config('seiger.settings.sSeo.generate_sitemap', 0) == 1
            && (bool)evo()->getConfig('check_sMultisite', false) === ($root !== null)) {
            $controller = new sSeoController();
            if ($root === null) {
                $previous = evo()->getConfig('site_url');
                evo()->setConfig('site_url', SitemapQueue::siteUrl());
                try {
                    $controller->generateSitemap();
                } finally {
                    evo()->setConfig('site_url', $previous);
                }
            } else {
                $controller->generateMultisiteSitemap($root);
            }
        }
        $task->progress = 100;
        $this->markFinished($task);
    }
}
