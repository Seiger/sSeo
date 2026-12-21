<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SeoTextFileWriter;
use Seiger\sSeo\Tests\Fixtures\Directories\Context;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/DirectoryContext.php';

/** Execute real editor bodies against inert site records and owned files, without CMS boot. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SeoTextEditorsTest extends TestCase
{
    private string $root;
    private const CONTROLLER = 'Seiger\\sSeo\\Tests\\Fixtures\\Directories\\sSeoController';

    /** Isolate CMS roots, controller imports, manager credentials and POST transport. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-text-editor-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        define('EVO_BASE_PATH', $this->root . '/');
        define('EVO_STORAGE_PATH', $this->root . '/storage/');
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $source = str_replace(['namespace Seiger\\sSeo\\Controllers;', 'use Seiger\\sMultisite\\Models\\sMultisite;'],
            ['namespace Seiger\\sSeo\\Tests\\Fixtures\\Directories;', 'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteRegistry as sMultisite;'], $source);
        file_put_contents($this->root . '/Controller.php', $source);
        require $this->root . '/Controller.php';
        Context::$sites = [(object)['key' => 'alpha'], (object)['key' => 'beta']];
        $this->core(true);
    }

    /** Clean only this process's temporary entries, without following directory links. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** Missing or malformed later content cannot clear or modify an earlier site's file. @since 1.4.0 */
    #[DataProvider('invalidBatches')]
    public function testEntireBatchIsValidatedBeforeWrites(string $kind, string $fault): void
    {
        $this->seed($kind);
        $body = ['alpha_' . $kind => 'new alpha', 'beta_' . $kind => 'new beta'];
        match ($fault) {
            'missing' => $body = ['alpha_' . $kind => 'new alpha'],
            'array' => $body['beta_' . $kind] = ['new'],
            'NUL' => $body['beta_' . $kind] = "new\0text",
            'UTF-8' => $body['beta_' . $kind] = "\xff",
            'key' => Context::$sites[1]->key = '../outside',
            'duplicate' => Context::$sites[1]->key = 'alpha',
            'file link' => symlink($this->root . '/outside', EVO_STORAGE_PATH . 'beta/' . $kind . '.txt'),
        };
        Context::$request = Request::create('/sseo/edit?beta_' . $kind . '=query-must-not-fill-missing', 'POST', $body);
        $this->save($kind, new (self::CONTROLLER)());
        self::assertSame(['error' => 'sSeo::global.seo_file_invalid_input'], Context::$flash);
        self::assertSame('old alpha', file_get_contents(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt'));
        self::assertFileDoesNotExist(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt.lock');
        self::assertCount(1, Context::$diagnostics);
    }

    /** @return iterable<string,array{string,string}> Both editors use identical preflight rules. @since 1.4.0 */
    public static function invalidBatches(): iterable
    {
        foreach (['robots', 'llms'] as $kind) {
            foreach (['missing', 'array', 'NUL', 'UTF-8', 'key', 'duplicate', 'file link'] as $fault) { yield "$kind $fault" => [$kind, $fault]; }
        }
    }

    /** Explicit multisite emptiness clears only that file; text bytes survive without decoding. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testExplicitClearingAndLiteralText(string $kind): void
    {
        $this->seed($kind);
        $literal = "# Україна <>& \$value\r\n";
        Context::$request = Request::create('/edit', 'POST', ['alpha_' . $kind => '', 'beta_' . $kind => $literal]);
        $this->save($kind, new (self::CONTROLLER)());
        self::assertSame(['success' => 'sSeo::global.success_updated'], Context::$flash);
        self::assertSame('', file_get_contents(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt'));
        self::assertSame($literal, file_get_contents(EVO_STORAGE_PATH . 'beta/' . $kind . '.txt'));
    }

    /** A failed later publication reports error, preserves that file and leaves earlier saves explicit. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testLaterIoFailureDoesNotPretendToBeBatchAtomic(string $kind): void
    {
        $this->seed($kind);
        file_put_contents(EVO_STORAGE_PATH . 'beta/' . $kind . '.txt', 'old beta');
        chmod(EVO_STORAGE_PATH . 'beta/' . $kind . '.txt', 0444);
        Context::$request = Request::create('/edit', 'POST', ['alpha_' . $kind => 'new alpha', 'beta_' . $kind => 'new beta']);
        $this->save($kind, new (self::CONTROLLER)());
        self::assertSame(['error' => 'sSeo::global.seo_file_write_failed'], Context::$flash);
        self::assertSame('new alpha', file_get_contents(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt'));
        self::assertSame('old beta', file_get_contents(EVO_STORAGE_PATH . 'beta/' . $kind . '.txt'));
        self::assertCount(1, Context::$diagnostics);
    }

    /** Single-site and empty multisite registries use the same root validation and publication. @since 1.4.0 */
    #[DataProvider('rootCases')]
    public function testRootEditor(string $kind, bool $multisite, mixed $content): void
    {
        $this->core($multisite);
        Context::$sites = [];
        file_put_contents(EVO_BASE_PATH . $kind . '.txt', 'old root');
        Context::$request = Request::create('/edit', 'POST', [$kind => $content]);
        $this->save($kind, new (self::CONTROLLER)());
        $error = $content === '' ? $kind . '_text_empty' : (!is_string($content) ? 'seo_file_invalid_input' : null);
        self::assertSame($error === null ? ['success' => 'sSeo::global.success_updated'] : ['error' => 'sSeo::global.' . $error], Context::$flash);
        self::assertSame($error === null ? $content : 'old root', file_get_contents(EVO_BASE_PATH . $kind . '.txt'));
    }

    /** @return iterable<string,array{string,bool,mixed}> Root fallback and noncoercing content cases. @since 1.4.0 */
    public static function rootCases(): iterable
    {
        foreach (['robots', 'llms'] as $kind) {
            foreach ([false, true] as $multisite) {
                foreach (['text', '0', '', []] as $index => $value) { yield "$kind $multisite $index" => [$kind, $multisite, $value]; }
            }
        }
    }

    /** Direct GET/POST calls require the existing file capability before inspecting filesystem/input. @since 1.4.0 */
    #[DataProvider('deniedCalls')]
    public function testDeniedManagerCannotReadOrWrite(string $method): void
    {
        $this->core(true, false);
        Context::$request = null;
        try { (new (self::CONTROLLER)())->$method(); self::fail('Expected denied access'); }
        catch (AccessDeniedHttpException) { self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH); }
        self::assertNull(Context::$navigation);
        self::assertSame([], Context::$flash);
    }

    /** @return array<string,array{string}> All public file endpoints. @since 1.4.0 */
    public static function deniedCalls(): array
    {
        return ['read robots' => ['robots'], 'read llms' => ['llms'], 'save robots' => ['updateRobots'], 'save llms' => ['updateLlms']];
    }

    /** Read preparation rejects unsafe stored site keys instead of offering another path's content. @since 1.4.0 */
    #[DataProvider('unsafeReadKeys')]
    public function testReadPathsRejectUnsafeSite(string $kind, mixed $key): void
    {
        Context::$sites = [(object)['key' => $key]];
        $this->expectException(UnprocessableEntityHttpException::class);
        (new (self::CONTROLLER)())->$kind();
    }

    /** @return iterable<string,array{string,mixed}> Invalid stored key types and traversal. @since 1.4.0 */
    public static function unsafeReadKeys(): iterable
    {
        foreach (['robots', 'llms'] as $kind) {
            foreach (['../outside', null, 42] as $index => $key) { yield "$kind $index" => [$kind, $key]; }
        }
    }

    /** @return array<string,array{string}> Independently visible file editors. @since 1.4.0 */
    public static function kinds(): array { return ['robots' => ['robots'], 'llms' => ['llms']]; }

    /** An incomplete batch cannot create the storage tree or source content from query input. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testMissingBatchDoesNotCreateDirectories(string $kind): void
    {
        Context::$request = Request::create('/edit?beta_' . $kind . '=query', 'POST', ['alpha_' . $kind => 'valid']);
        $this->save($kind, new (self::CONTROLLER)());
        self::assertSame(['error' => 'sSeo::global.seo_file_invalid_input'], Context::$flash);
        self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH);
    }

    /** Read-only files can still be selected for viewing without creating directories or sidecars. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testReadPathDoesNotRequireWritePermission(string $kind): void
    {
        file_put_contents(EVO_BASE_PATH . $kind . '.txt', 'readable');
        chmod(EVO_BASE_PATH . $kind . '.txt', 0444);
        $method = new \ReflectionMethod(self::CONTROLLER, 'seoTextPath');
        self::assertSame(EVO_BASE_PATH . $kind . '.txt', $method->invoke(new (self::CONTROLLER)(), EVO_BASE_PATH, $kind . '.txt'));
        self::assertFileDoesNotExist(EVO_BASE_PATH . $kind . '.txt.lock');
        self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH);
    }

    /** Provide authorized/denied manager identity without constructing the CMS. @since 1.4.0 */
    private function core(bool $multisite, bool $allowed = true): void
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn(true);
        $core->method('getLoginUserID')->with('mgr')->willReturn(42);
        $core->method('hasPermission')->willReturn($allowed);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $key === 'check_sMultisite' ? $multisite : $default);
        Context::$core = $core;
    }

    /** Seed only the earlier site's file; the later file can be a missing/special target. @since 1.4.0 */
    private function seed(string $kind): void
    {
        mkdir(EVO_STORAGE_PATH . 'alpha', 0700, true);
        mkdir(EVO_STORAGE_PATH . 'beta', 0700);
        file_put_contents(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt', 'old alpha');
    }

    /** Assert the existing named GET/303/no-store contract on success and failure. @since 1.4.0 */
    private function save(string $kind, object $controller): void
    {
        if (!Context::$request->request->has('_sseo_versions')) {
            $versions = [];
            foreach (Context::$request->post() as $field => $text) {
                if ($field !== $kind && !str_ends_with($field, '_' . $kind)) { continue; }
                $key = $field === $kind ? null : substr($field, 0, -strlen('_' . $kind));
                try {
                    $versions[$field] = (new SeoTextFileWriter())->snapshot($key === null ? EVO_BASE_PATH : EVO_STORAGE_PATH, $kind . '.txt', $key, EVO_BASE_PATH)['version'];
                } catch (\InvalidArgumentException|\Seiger\sSeo\Support\DirectoryCreationException) {
                    $versions[$field] = 'sseo-text-v1:' . str_repeat('0', 64);
                }
            }
            Context::$request->request->set('_sseo_versions', $versions);
        }
        $method = $kind === 'robots' ? 'updateRobots' : 'updateLlms';
        $controller->$method();
        self::assertSame(['path' => '/sseo/' . $kind, 'status' => 303, 'headers' => ['Cache-Control' => 'no-store']], Context::$navigation);
    }
}
