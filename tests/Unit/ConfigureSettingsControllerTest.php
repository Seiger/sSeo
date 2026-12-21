<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/** Run actual Configure authorization/validation before persistent and cache boundaries. @since 1.4.0 */
class ConfigureSettingsControllerTest extends TestCase
{
    private array $previous;

    /** Bind an authenticated manager without constructing the CMS or starting a session. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->previous = [Context::$core, Context::$request, Transport::$flash, Transport::$diagnostics];
        Transport::$flash = []; Transport::$diagnostics = [];
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn(true);
        $core->method('getLoginUserID')->with('mgr')->willReturn(42);
        $core->method('hasPermission')->willReturn(1);
        $core->expects(self::never())->method('getConfig');
        $core->expects(self::never())->method('clearCache');
        Context::$core = $core;
    }

    /** Restore shared fixture state after each controller boundary check. @since 1.4.0 */
    protected function tearDown(): void
    {
        [Context::$core, Context::$request, Transport::$flash, Transport::$diagnostics] = $this->previous;
    }

    /** The actual action rejects the entire POST before writer selection, navigation or cache access. @since 1.4.0 */
    #[DataProvider('invalidPosts')]
    public function testInvalidPostHasNoPersistenceEffects(array $body): void
    {
        Context::$request = Request::create('/sseo/configure', 'POST', $body);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings', 'settingsWriter', 'editorRedirect'])->getMock();
        foreach (['saveSettings', 'settingsWriter', 'editorRedirect'] as $method) { $controller->expects(self::never())->method($method); }
        try { $controller->updateConfigure(); self::fail('Expected Configure validation failure'); }
        catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame('sSeo::global.settings_invalid_input', $exception->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $exception->getPrevious());
        }
        self::assertSame([], Transport::$flash); self::assertSame([], Transport::$diagnostics);
    }

    /** @return iterable<string,array{array}> Mixed valid/invalid fields and server-only keys. @since 1.4.0 */
    public static function invalidPosts(): iterable
    {
        yield 'empty' => [[]]; yield 'csrf only' => [['_token' => 'token']];
        foreach (['meta_tags_mode' => 'append', 'manage_www' => '2garbage', 'redirects_enabled' => 'yes',
            'generate_sitemap' => -1, 'paginates_get' => 'invalid key', 'noindex_get' => ['search'],
            'product_attribute_aliases' => "color,\nsize", 'redirect_trusted_origins' => ['https://other.test'],
            'template_snippet_allowlist' => ['Unapproved'], 'force_lowercase' => true, 'gtm_container_id' => 'GTM-ABC123'] as $field => $value) {
            yield $field => [array_replace(['paginates_get' => 'Page', 'meta_tags_mode' => 'fill'], [$field => $value])];
        }
        foreach (['meta_tags_mode', 'manage_www', 'redirects_enabled', 'generate_sitemap', 'paginates_get', 'noindex_get', 'product_attribute_aliases'] as $field) {
            yield "$field array" => [[$field => ['poison']]];
            yield "$field null" => [[$field => null]];
        }
    }

    /** Queries cannot supply settings, override body values or force extra persistent keys. @since 1.4.0 */
    public function testOnlyValidatedPartialPostReachesWriter(): void
    {
        Context::$request = Request::create('/sseo/configure?paginates_get=bad%20key&manage_www=garbage&force_lowercase=1',
            'POST', ['_token' => 'token', 'paginates_get' => 'Page', 'generate_sitemap' => '0', 'noindex_get' => 'filter,filter, 0 ']);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings'])->getMock();
        $controller->expects(self::once())->method('saveSettings')
            ->with(['paginates_get' => 'Page', 'generate_sitemap' => 0, 'noindex_get' => ['filter', '0']], 'sSeo.configure');
        $controller->updateConfigure();
        self::assertSame([], Transport::$flash);
    }

    /** A valid query string cannot repair a missing Configure POST body. @since 1.4.0 */
    public function testQueryOnlyUpdateIsRejected(): void
    {
        Context::$request = Request::create('/sseo/configure?paginates_get=Page', 'POST', ['_token' => 'token']);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings'])->getMock();
        $controller->expects(self::never())->method('saveSettings');
        $this->expectException(UnprocessableEntityHttpException::class);
        $controller->updateConfigure();
    }

    /** Access denial stays ahead of parsing malformed field types. @since 1.4.0 */
    public function testAuthorizationPrecedesInvalidInput(): void
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->willReturn(false);
        $core->expects(self::never())->method('getConfig'); $core->expects(self::never())->method('clearCache');
        Context::$core = $core;
        Context::$request = Request::create('/sseo/configure', 'POST', ['paginates_get' => []]);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings'])->getMock();
        $controller->expects(self::never())->method('saveSettings');
        $this->expectException(AccessDeniedHttpException::class);
        $controller->updateConfigure();
    }

    /** Real invalid/partial/clear actions preserve old config and unrelated values in owned storage. @since 1.4.0 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('lockStates')]
    public function testRealWriterOnlyReceivesValidatedPartialUpdates(bool $existingLock): void
    {
        self::assertFalse(defined('EVO_CORE_PATH'));
        $root = sys_get_temp_dir() . '/sseo-configure-input-' . bin2hex(random_bytes(12));
        $directory = $root . '/custom/config/seiger/settings';
        mkdir($directory, 0700, true);
        define('EVO_CORE_PATH', $root . '/');
        $path = $directory . '/sSeo.php';
        $initial = ['meta_tags_mode' => 'fill', 'manage_www' => 2, 'paginates_get' => 'ExistingPage',
            'noindex_get' => ['keep'], 'redirects_enabled' => 0, 'generate_sitemap' => 1,
            'product_attribute_aliases' => ['color'], 'custom_marker' => '$literal',
            'redirect_trusted_origins' => ['https://example.test'], 'template_snippet_allowlist' => ['SeoTitle']];
        $bytes = '<?php return ' . var_export($initial, true) . ';';
        file_put_contents($path, $bytes);
        if ($existingLock) { file_put_contents($path . '.lock', 'existing coordination bytes'); }
        try {
            $core = $this->createMock(Core::class);
            $core->method('isLoggedIn')->with('mgr')->willReturn(true);
            $core->method('getLoginUserID')->with('mgr')->willReturn(42);
            $core->method('hasPermission')->willReturn(1);
            $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => $default);
            $core->expects(self::exactly(2))->method('clearCache')->with('full');
            Context::$core = $core;
            Context::$request = Request::create('/sseo/configure', 'POST', ['meta_tags_mode' => 'replace', 'noindex_get' => []]);
            try { (new sSeoController())->updateConfigure(); self::fail('Expected atomic rejection'); }
            catch (UnprocessableEntityHttpException) { self::assertSame($bytes, file_get_contents($path)); }
            if ($existingLock) { self::assertSame('existing coordination bytes', file_get_contents($path . '.lock')); }
            else { self::assertFileDoesNotExist($path . '.lock'); }
            self::assertSame([], Transport::$flash); self::assertSame([], Transport::$diagnostics);
            self::assertSame([], glob($directory . '/.sSeo.php.*.tmp'));

            Context::$request = Request::create('/sseo/configure?manage_www=0', 'POST', ['paginates_get' => 'NewPage', '_sseo_settings_versions' => \Seiger\sSeo\Support\SettingsFormState::capture('configure', $initial, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', ['paginates_get'])['versions']]);
            (new sSeoController())->updateConfigure();
            self::assertSame(array_replace($initial, ['paginates_get' => 'NewPage']), require $path);
            self::assertSame(['success' => 'sSeo::global.success_updated'], Transport::$flash);

            Context::$request = Request::create('/sseo/configure', 'POST', ['noindex_get' => '', 'product_attribute_aliases' => ' , ', '_sseo_settings_versions' => \Seiger\sSeo\Support\SettingsFormState::capture('configure', require $path, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', ['noindex_get', 'product_attribute_aliases'])['versions']]);
            (new sSeoController())->updateConfigure();
            self::assertSame(array_replace($initial, ['paginates_get' => 'NewPage', 'noindex_get' => [], 'product_attribute_aliases' => []]), require $path);
            self::assertSame([], Transport::$diagnostics);
        } finally {
            foreach (glob($directory . '/.sSeo.php.*.tmp') as $file) { unlink($file); }
            foreach ([$path, $path . '.lock'] as $file) { if (is_file($file)) { unlink($file); } }
            foreach (['custom/config/seiger/settings', 'custom/config/seiger', 'custom/config', 'custom', ''] as $part) {
                rmdir($root . ($part === '' ? '' : '/' . $part));
            }
        }
    }

    /** @return array<string,array{bool}> Both missing and pre-existing coordination files remain unchanged on invalid input. @since 1.4.0 */
    public static function lockStates(): array { return ['missing lock' => [false], 'existing lock' => [true]]; }
}
