<?php namespace Seiger\sSeo\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * Class PublishAssets
 *
 * Prunes outdated published assets and republishes package files.
 * - Deletes specific target files before publish
 * - Calls vendor:publish for this provider
 */
class PublishAssets extends Command
{
    /** @var string */
    protected $signature = 'sseo:publish {--no-prune : Do not delete existing files before publish}';

    /** @var string */
    protected $description = 'Publish sSeo assets (with optional prune).';

    /** Install missing configuration and refresh only public assets. @since 2.0.0 */
    public function handle(Filesystem $fs): int
    {
        // 1) Targets to delete before publishing
        $targets = [
            public_path('assets/site/sseo.min.css'),
            public_path('assets/site/sseo.js'),
            public_path('assets/site/seigerit.tooltip.js'),
            public_path('assets/modules/sseo/module.css'),
        ];

        if (!$this->option('no-prune')) {
            foreach ($targets as $path) {
                // File::delete() is safe even if file does not exist
                $fs->delete($path);
            }
        }

        // A package update must preserve the site's saved configuration.
        $result = $this->call('vendor:publish', [
            '--provider' => 'Seiger\sSeo\sSeoServiceProvider',
            '--tag' => ['sseo-config'],
        ]);
        if ($result !== self::SUCCESS) {
            return $result;
        }

        // Only package-owned images are replaceable.
        $result = $this->call('vendor:publish', [
            '--provider' => 'Seiger\sSeo\sSeoServiceProvider',
            '--tag' => ['sseo-assets'],
            '--force' => true,
        ]);

        if ($result !== self::SUCCESS) {
            return $result;
        }
        $this->info('sSeo assets published.');
        return self::SUCCESS;
    }
}
