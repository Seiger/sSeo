<?php

declare(strict_types=1);

namespace Seiger\sSeo\Tests\Integration;

use EvolutionCMS\ServiceProvider;
use EvoUI\EvoUI;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Livewire\Component;
use PDO;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Livewire\ModulePanel;
use Seiger\sSeo\sSeoServiceProvider;

/**
 * Check the local provider, manager routes and schema using isolated Illuminate services.
 *
 * @since 2.0.0
 */
final class PackageWiringTest extends TestCase
{
    /**
     * Check the actual provider and UI classes loaded by the selected Composer profile.
     *
     * @since 2.0.0
     */
    public function testLocalProviderLoadsWithManagerDependencies(): void
    {
        $provider = new \ReflectionClass(sSeoServiceProvider::class);
        self::assertSame(realpath(dirname(__DIR__, 2) . '/src/sSeoServiceProvider.php'), $provider->getFileName());
        self::assertTrue($provider->isSubclassOf(ServiceProvider::class));
        self::assertTrue(class_exists(EvoUI::class));
        self::assertTrue(is_subclass_of(ModulePanel::class, Component::class));
    }

    /**
     * Register the shipped routes without dispatching any manager requests.
     *
     * @since 2.0.0
     */
    public function testManagerRoutesUseTheExpectedMethodsAndController(): void
    {
        $app = new Container();
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        $previous = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('router');
        Facade::setFacadeApplication($app);
        try {
            require dirname(__DIR__, 2) . '/src/Http/routes.php';
            $routes = $router->getRoutes();
            $routes->refreshNameLookups();

            $actions = [
                'module' => 'module', 'dashboard' => 'dashboard', 'redirects' => 'redirects',
                'templates' => 'templates', 'robots' => 'robots', 'analytics' => 'analytics',
                'configure' => 'configure', 'utemplates' => 'updateTemplates', 'urobots' => 'updateRobots',
                'uanalytics' => 'updateAnalytics', 'uconfigure' => 'updateConfigure', 'modulesave' => 'updateModuleFields',
            ];
            foreach ($actions as $name => $action) {
                $route = $routes->getByName('sSeo.' . $name);
                self::assertNotNull($route, $name);
                self::assertContains($name === $action ? 'GET' : 'POST', $route->methods(), $name);
                self::assertContains('mgr', $route->middleware(), $name);
                self::assertContains(\EvolutionCMS\Middleware\VerifyCsrfToken::class, $route->middleware(), $name);
                $guard = match ($name) {
                    'redirects' => \Seiger\sSeo\Http\Middleware\ManageSeoRedirects::class,
                    'templates', 'utemplates' => \Seiger\sSeo\Http\Middleware\ManageSeoTemplates::class,
                    'robots', 'urobots' => \Seiger\sSeo\Http\Middleware\ManageSeoFiles::class,
                    'analytics', 'uanalytics', 'configure', 'uconfigure' => \Seiger\sSeo\Http\Middleware\ManageSeoSettings::class,
                    default => null,
                };
                if ($guard) {
                    self::assertContains($guard, $route->middleware(), $name);
                }
                self::assertSame(sSeoController::class . '@' . $action, $route->getActionName());
                self::assertTrue(method_exists(sSeoController::class, $action));
            }
        } finally {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($previous);
        }
    }

    /**
     * Run both directions of the real migration against a private in-memory database.
     *
     * @since 2.0.0
     */
    public function testMigrationCreatesAndDropsBothTables(): void
    {
        $app = new Container();
        $schema = (new SQLiteConnection(new PDO('sqlite::memory:')))->getSchemaBuilder();
        $app->instance('db.schema', $schema);
        $previous = Facade::getFacadeApplication();
        Facade::setFacadeApplication($app);
        try {
            $migration = require dirname(__DIR__, 2) . '/database/migrations/2024_11_18_094556_create_s_seo_table.php';
            $migration->up();
            self::assertTrue($schema->hasColumns('s_seo', ['seoid', 'resource_id', 'domain_key', 'lang']));
            self::assertTrue($schema->hasColumns('s_redirects', ['site_key', 'old_url', 'new_url', 'type']));
            $migration->down();
            self::assertFalse($schema->hasTable('s_seo'));
            self::assertFalse($schema->hasTable('s_redirects'));
        } finally {
            Facade::setFacadeApplication($previous);
        }
    }

    /** Register one permissions migration in the console and isolate force-published images. @since 2.0.0 */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testConsoleRegistersPermissionsAndProtectsSettingsDuringPublication(): void
    {
        require dirname(__DIR__) . '/Fixtures/PublicationPaths.php';
        $app = new class extends Container {
            public function runningInConsole(): bool { return true; }
        };
        $migrator = new class {
            public array $paths = [];
            public function path(string $path): void { $this->paths[] = $path; }
        };
        $app->instance('migrator', $migrator);
        $provider = new class($app) extends sSeoServiceProvider {
            protected function mergeConfigFrom($path, $key) {}
            public function commands($commands) {}
        };
        $provider->boot();
        self::assertSame([dirname(__DIR__, 2) . '/database/migrations'], $migrator->paths);
        self::assertSame(
            [$migrator->paths[0] . '/2026_12_17_000000_add_sseo_permissions.php'],
            glob($migrator->paths[0] . '/*_add_sseo_*permission*.php')
        );
        $settings = $provider::pathsToPublish($provider::class, 'sseo-config');
        $assets = $provider::pathsToPublish($provider::class, 'sseo-assets');
        self::assertContains('custom/seiger/settings/sSeo.php', $settings);
        self::assertCount(2, $assets);
        self::assertSame([], array_intersect($settings, $assets));
        foreach ($assets as $path) {
            self::assertStringEndsWith('.svg', $path);
        }
    }
}
