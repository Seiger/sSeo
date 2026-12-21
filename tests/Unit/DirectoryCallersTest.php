<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Seiger\sSeo\Support\DirectoryCreationException;
use Seiger\sSeo\Support\DirectoryPolicy;
use Seiger\sSeo\Tests\Fixtures\Directories\Context;

require_once dirname(__DIR__) . '/Fixtures/DirectoryContext.php';

/**
 * Exercise unchanged production controller bodies with inert models and response transport.
 *
 * A private source copy substitutes only its namespace and model/facade imports.
 * Each child owns constants and disposable files; actual directory/config/file
 * operations run without the CMS application, network or site database.
 *
 * @since 1.4.0
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DirectoryCallersTest extends TestCase
{
    private const CONTROLLER = 'Seiger\\sSeo\\Tests\\Fixtures\\Directories\\sSeoController';
    private string $root;
    private int $previousMask;

    /**
     * Load a body-preserving controller copy and isolate all filesystem constants.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        self::assertFalse(defined('EVO_STORAGE_PATH'));
        self::assertFalse(defined('EVO_CORE_PATH'));
        self::assertFalse(defined('EVO_BASE_PATH'));
        $this->root = sys_get_temp_dir() . '/sseo-directory-callers-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        define('EVO_STORAGE_PATH', $this->root . '/storage/');
        define('EVO_CORE_PATH', $this->root . '/core/');
        define('EVO_BASE_PATH', $this->root . '/');
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $substitutions = [
            'namespace Seiger\\sSeo\\Controllers;' => 'namespace Seiger\\sSeo\\Tests\\Fixtures\\Directories;',
            'use Seiger\\sMultisite\\Models\\sMultisite;' => 'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteRegistry as sMultisite;',
            'use EvolutionCMS\\Models\\SiteContent;' => 'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\EmptyContent as SiteContent;',
            '\\Seiger\\sMultisite\\Facades\\sMultisite::scheme' => '\\Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteUrl::scheme',
        ];
        foreach ($substitutions as $from => $to) {
            self::assertStringContainsString($from, $source);
            $source = str_replace($from, $to, $source);
        }
        $copy = $this->root . '/Controller.php';
        file_put_contents($copy, $source);
        require $copy;
        $this->previousMask = umask(0027);
        Context::$sites = [(object)['key' => 'alpha', 'resource' => 42, 'domain' => 'example.test', 'site_start' => 1]];
        Context::$request = Request::create('/sseo/fixture', 'POST', ['alpha_robots' => 'robots body', 'alpha_llms' => 'llms body']);
    }

    /**
     * Restore umask and remove only this child process's known temporary root.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        umask($this->previousMask);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /**
     * All four callers share fallback parsing, honor umask and retain their successful writes.
     *
     * @param string $scenario Existing controller entry.
     * @param mixed $configured CMS raw mode or absent setting.
     * @param int $mask Test process umask.
     * @param int $expected Resulting POSIX mode.
     * @since 1.4.0
     */
    #[DataProvider('callerModes')]
    public function testCallersUseTheSharedPolicy(string $scenario, mixed $configured, int $mask, int $expected): void
    {
        umask($mask);
        $this->core($configured, $scenario === 'config');
        $this->invoke($scenario, new (self::CONTROLLER)());
        $file = $this->destination($scenario);
        self::assertFileExists($file);
        if (PHP_OS_FAMILY !== 'Windows') {
            clearstatcache(true, dirname($file));
            self::assertSame($expected, fileperms(dirname($file)) & 0777);
        }
        self::assertSame($mask, umask());
        self::assertSame([], Context::$diagnostics);
        if ($scenario !== 'sitemap') {
            self::assertSame(['success' => 'sSeo::global.success_updated'], Context::$flash);
        }
        if ($scenario === 'config') { self::assertSame(['paginates_get' => 'PageFixture'], require $file); }
        elseif ($scenario === 'sitemap') { self::assertStringContainsString('<urlset ', file_get_contents($file)); }
        else { self::assertSame($scenario . ' body', file_get_contents($file)); }
    }

    /**
     * Check the default, invalid input, explicit octal and native bitmask for every caller.
     *
     * @return iterable<string, array{string, mixed, int, int}>
     * @since 1.4.0
     */
    public static function callerModes(): iterable
    {
        foreach (['robots', 'llms', 'sitemap', 'config'] as $scenario) {
            yield $scenario . ' default' => [$scenario, null, 0000, 0755];
            yield $scenario . ' invalid' => [$scenario, '0779', 0027, 0750];
            yield $scenario . ' broad masked' => [$scenario, '0777', 0027, 0750];
            yield $scenario . ' group bits' => [$scenario, 0770, 0002, 0770];
        }
    }

    /**
     * A real obstructing parent produces an explicit error before any destination write.
     *
     * @param string $scenario Existing controller entry.
     * @since 1.4.0
     */
    #[DataProvider('scenarios')]
    public function testCreationFailurePreventsTheFileWrite(string $scenario): void
    {
        $this->core('0755', false);
        file_put_contents($scenario === 'config' ? $this->root . '/core' : $this->root . '/storage', 'obstruction');
        $controller = new (self::CONTROLLER)();
        if ($scenario === 'sitemap') {
            try { $this->invoke($scenario, $controller); self::fail('Sitemap generation must report the failure.'); }
            catch (DirectoryCreationException $exception) { self::assertStringContainsString('obstructed', $exception->getMessage()); }
            self::assertSame([], Context::$flash);
        } else {
            $this->invoke($scenario, $controller);
            self::assertSame(['error' => 'sSeo::global.' . ($scenario === 'config' ? 'settings_save_failed' : 'directory_creation_failed')], Context::$flash);
        }
        self::assertFileDoesNotExist($this->destination($scenario));
        self::assertCount(1, Context::$diagnostics);
        self::assertStringContainsString('failed:', Context::$diagnostics[0]);
    }

    /**
     * Existing directories retain their modes even when a broader valid mode is configured.
     *
     * @param string $scenario Existing controller entry.
     * @since 1.4.0
     */
    #[DataProvider('scenarios')]
    public function testCallersDoNotChmodExistingDirectories(string $scenario): void
    {
        $this->core('0777', $scenario === 'config');
        $directory = dirname($this->destination($scenario));
        mkdir($directory, 0700, true);
        $before = fileperms($directory) & 0777;
        $this->invoke($scenario, new (self::CONTROLLER)());
        clearstatcache(true, $directory);
        self::assertSame($before, fileperms($directory) & 0777);
        self::assertFileExists($this->destination($scenario));
    }

    /**
     * Keep each file destination's integration case visible independently.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function scenarios(): array
    {
        return ['robots' => ['robots'], 'llms' => ['llms'], 'sitemap' => ['sitemap'], 'config' => ['config']];
    }

    /**
     * Configure only the values needed by actual file methods; CMS construction stays disabled.
     *
     * @param mixed $configured Raw host mode; null simulates a missing setting.
     * @param bool $cacheClear Expect a successful config publication to invalidate cache.
     * @return void
     * @since 1.4.0
     */
    private function core(mixed $configured, bool $cacheClear): void
    {
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static function ($key, $default = null) use ($configured) {
            return match ($key) {
                'new_folder_permissions' => $configured ?? $default,
                'check_sMultisite' => true,
                default => $default,
            };
        });
        $core->method('isLoggedIn')->with('mgr')->willReturn(true);
        $core->method('getLoginUserID')->with('mgr')->willReturn(42);
        $core->method('hasPermission')->willReturn(true);
        $core->method('getChildIds')->willReturn([]);
        $core->expects($cacheClear ? self::once() : self::never())->method('clearCache')->with('full');
        Context::$core = $core;
    }

    /**
     * Enter actual production method bodies, including protected config transaction transport.
     *
     * @param string $scenario Selected file workflow.
     * @param object $controller Isolated controller instance.
     * @return void
     * @since 1.4.0
     */
    private function invoke(string $scenario, object $controller): void
    {
        if ($scenario === 'config') {
            Context::$request->request->set('paginates_get', 'PageFixture');
            Context::$request->request->set('_sseo_settings_versions', \Seiger\sSeo\Support\SettingsFormState::capture('configure', [], require dirname(__DIR__, 2) . '/config/sSeoSettings.php', ['paginates_get'])['versions']);
        }
        if (in_array($scenario, ['robots', 'llms'], true)) {
            try {
                $version = (new \Seiger\sSeo\Support\SeoTextFileWriter())->snapshot(EVO_STORAGE_PATH, $scenario . '.txt', 'alpha', EVO_BASE_PATH)['version'];
            } catch (\InvalidArgumentException|DirectoryCreationException) {
                $version = 'sseo-text-v1:' . str_repeat('0', 64);
            }
            Context::$request->request->set('_sseo_versions', ['alpha_' . $scenario => $version]);
        }
        match ($scenario) {
            'robots' => $controller->updateRobots(),
            'llms' => $controller->updateLlms(),
            'sitemap' => $controller->generateMultisiteSitemap(42),
            'config' => (new ReflectionMethod($controller, 'saveSettings'))->invoke($controller, ['paginates_get' => 'PageFixture']),
        };
        if ($scenario !== 'sitemap') {
            self::assertSame('/sseo/' . ($scenario === 'config' ? 'configure' : $scenario), Context::$navigation['path']);
            self::assertSame(303, Context::$navigation['status']);
            self::assertSame(['Cache-Control' => 'no-store'], Context::$navigation['headers']);
        }
    }

    /**
     * Resolve only destinations beneath the child's private storage root.
     *
     * @param string $scenario Selected file workflow.
     * @return string Temporary output path.
     * @since 1.4.0
     */
    private function destination(string $scenario): string
    {
        return $scenario === 'config' ? EVO_CORE_PATH . 'custom/config/seiger/settings/sSeo.php'
            : EVO_STORAGE_PATH . 'alpha/' . ($scenario === 'sitemap' ? 'sitemap.xml' : $scenario . '.txt');
    }
}
