<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use EvolutionCMS\Core;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SettingsFormState as State;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/** Exercise real locked config saves, GET snapshots, session drafts and Blade without CMS startup. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SettingsConflictEditorTest extends TestCase
{
    private string $root;
    private string $path;
    private Store $session;
    private sSeoController $controller;
    private int $clears = 0;

    /** Allocate only owned files and in-memory identity/session services. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-settings-form-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        define('EVO_CORE_PATH', $this->root . '/');
        $this->path = $this->root . '/custom/config/seiger/settings/sSeo.php';
        $this->session = new Store('sseo-settings-form', new ArraySessionHandler(120));
        $this->session->start();
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->willReturn(true); $core->method('getLoginUserID')->willReturn(42);
        $core->method('hasPermission')->willReturn(1);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => in_array($key, ['sseo_pro', 'check_sCommerce'], true) ? true : $default);
        $core->method('clearCache')->willReturnCallback(function (): void { $this->clears++; });
        Context::$core = $core; Transport::$settings = ['seiger.settings.sSeo.paginates_get' => 'StaleCachedValue'];
        Transport::$diagnostics = [];
        $this->request();
        $this->controller = new class extends sSeoController {
            /** Keep real GET preparation while avoiding manager assets and application rendering. @since 1.4.0 */
            public function view(string $view, array $data = []): array { return $data; }
            /** Supply only deterministic editor GET navigation with the real request session. @since 1.4.0 */
            protected function editorRedirect(string $name): RedirectResponse
            {
                return (new RedirectResponse('/sseo/' . substr($name, 5), 303, ['Cache-Control' => 'no-store']))->setSession(Context::$request->session());
            }
        };
    }

    /** Remove only this child-owned tree; sessions never use a shared backend. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname()); }
        rmdir($this->root);
    }

    /** A full stale form only writes user edits, preserving independently changed fields and server keys. @since 1.4.0 */
    #[DataProvider('editors')]
    public function testIndependentChangesMerge(string $editor, array $initial, string $a, mixed $newA, string $b, mixed $newB): void
    {
        $this->seed($initial + ['server_only' => ['keep']]);
        $form = $this->form($editor);
        $this->save($editor, array_replace($form['input'], [$a => $newA]), $form['versions']);
        $this->save($editor, array_replace($form['input'], [$b => $newB]), $form['versions']);
        $saved = (new SettingsFileWriter())->snapshot($this->path);
        self::assertSame($newA, $saved[$a]); self::assertSame($newB, $saved[$b]);
        self::assertSame(['keep'], $saved['server_only']); self::assertSame(2, $this->clears);
        self::assertSame('sSeo::global.success_updated', $this->session->get('success'));
    }

    /** A single overlapping edit rejects all writes; only intended fields become drafts and fresh retry works. @since 1.4.0 */
    #[DataProvider('editors')]
    public function testConflictRetainsIntentAndRetries(string $editor, array $initial, string $a, mixed $newA, string $b, mixed $newB): void
    {
        $this->seed($initial); $old = $this->form($editor);
        $currentA = $editor === 'configure' ? 'ConcurrentPage' : 'GTM-CURRENT';
        $this->seed(array_replace($initial, [$a => $currentA]));
        $bytes = file_get_contents($this->path);
        $payload = array_replace($old['input'], [$a => $newA, $b => $newB]);
        $response = $this->save($editor, $payload, $old['versions']);
        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame($bytes, file_get_contents($this->path)); self::assertSame(0, $this->clears);
        self::assertSame([], glob(dirname($this->path) . '/.sSeo.php.*.tmp'));
        self::assertSame('sSeo::global.settings_conflict', $this->session->get('error'));
        self::assertSame(['sseo_settings_draft' => [$editor => array_intersect_key($payload, [$a => true, $b => true])]], $this->session->getOldInput());
        $this->session->save(); $this->session->start(); $this->request();
        $fresh = $this->form($editor);
        self::assertSame($newA, $fresh['input'][$a]); self::assertSame((string)$newB, $fresh['input'][$b]);
        self::assertSame($currentA, $fresh['current'][$a]); self::assertNotSame($old['versions'][$a], $fresh['versions'][$a]);
        // The remaining fields use fresh saved values rather than the old full form.
        foreach (array_diff(array_keys($fresh['input']), [$a, $b]) as $key) { self::assertSame($fresh['current'][$key], $fresh['input'][$key]); }
        $this->save($editor, $fresh['input'], $fresh['versions']);
        $saved = (new SettingsFileWriter())->snapshot($this->path);
        self::assertSame($newA, $saved[$a]); self::assertSame($newB, $saved[$b]); self::assertSame(1, $this->clears);
    }

    /** @return array<string,array> Configure/Analytics with a third untouched field. @since 1.4.0 */
    public static function editors(): array
    {
        return [
            'configure' => ['configure', ['paginates_get' => 'page', 'redirects_enabled' => 1, 'manage_www' => 2], 'paginates_get', 'NewPage', 'redirects_enabled', 0],
            'analytics' => ['analytics', ['gtm_container_id' => 'GTM-OLD', 'ga4_measurement_id' => 'G-OLD'], 'gtm_container_id', 'GTM-NEW', 'ga4_measurement_id', 'G-NEW'],
        ];
    }

    /** No-op forms, readonly GETs and absent configs never create directories/locks or clear caches. @since 1.4.0 */
    public function testNoOpAndFreshReadOnlyGet(): void
    {
        $form = $this->controller->configure()['settingsForm'];
        self::assertSame('page', $form['input']['paginates_get']);
        $this->save('configure', $form['input'], $form['versions']);
        self::assertDirectoryDoesNotExist($this->root . '/custom'); self::assertSame(0, $this->clears);
        $this->seed(['paginates_get' => 'FreshFile']); chmod($this->path, 0444);
        $this->request(); $fresh = $this->controller->configure()['settingsForm'];
        self::assertSame('FreshFile', $fresh['input']['paginates_get']);
        self::assertFileDoesNotExist($this->path . '.lock');
    }

    /** Missing metadata preserves all valid input before any writer effect; wrong-editor old input is ignored. @since 1.4.0 */
    #[DataProvider('legacyVersions')]
    public function testLegacyFormDraft(mixed $versions): void
    {
        $response = $this->save('configure', ['paginates_get' => 'MyPage', 'noindex_get' => ''], $versions);
        self::assertSame('/sseo/configure', $response->getTargetUrl());
        self::assertDirectoryDoesNotExist($this->root . '/custom');
        self::assertSame(['sseo_settings_draft' => ['configure' => ['paginates_get' => 'MyPage', 'noindex_get' => '']]], $this->session->getOldInput());
        $this->request(); $form = $this->controller->configure()['settingsForm'];
        self::assertSame('MyPage', $form['input']['paginates_get']);
        self::assertSame('', $form['input']['noindex_get']); self::assertSame(0, $this->clears);
        $analytics = $this->controller->analytics()['settingsForm'];
        self::assertSame('', $analytics['input']['gtm_container_id']);
    }

    /** @return array<string,array{mixed}> Missing, wrong type, missing key and malformed per-key versions. @since 1.4.0 */
    public static function legacyVersions(): array { return ['missing' => [null], 'scalar' => ['invalid'], 'empty' => [[]], 'bad token' => [['paginates_get' => []]]]; }

    /** Partial registered-site Analytics updates merge with Configure and retain untouched site fields. @since 1.4.0 */
    public function testCrossEditorAndMultisiteMerge(): void
    {
        $this->seed(['alpha_gtm_container_id' => 'GTM-A', 'beta_ga4_measurement_id' => 'G-B']);
        $analytics = $this->form('analytics', ['alpha', 'beta']); $configure = $this->form('configure');
        $this->save('configure', ['paginates_get' => 'Page2'], $configure['versions']);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['analyticsSiteKeys', 'editorRedirect'])->getMock();
        $controller->method('analyticsSiteKeys')->willReturn(['alpha', 'beta']);
        $controller->method('editorRedirect')->willReturn((new RedirectResponse('/sseo/analytics', 303))->setSession($this->session));
        $this->request(['alpha_gtm_container_id' => 'gtm-new', '_sseo_settings_versions' => $analytics['versions']]);
        $controller->updateAnalytics();
        $saved = (new SettingsFileWriter())->snapshot($this->path);
        self::assertSame('GTM-NEW', $saved['alpha_gtm_container_id']); self::assertSame('G-B', $saved['beta_ga4_measurement_id']);
        self::assertSame('Page2', $saved['paginates_get']); self::assertSame(2, $this->clears);
    }

    /** Multisite GET uses registered raw keys and current saved IDs; drafts do not alter active badges. @since 1.4.0 */
    public function testMultisiteGetAndMarkup(): void
    {
        class_alias(SettingsFormSites::class, 'Seiger\\sMultisite\\Models\\sMultisite');
        $core = $this->createMock(Core::class); $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(42); $core->method('hasPermission')->willReturn(1);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => $key === 'check_sMultisite' ? true : $default);
        $core->expects(self::never())->method('clearCache'); Context::$core = $core;
        $this->seed(['alpha_gtm_container_id' => 'GTM-A', 'beta_ga4_measurement_id' => 'G-B']);
        $this->session->flashInput(['sseo_settings_draft' => ['analytics' => ['alpha_gtm_container_id' => 'GTM-DRAFT']]]);
        $data = $this->controller->analytics();
        self::assertSame('GTM-DRAFT', $data['settingsForm']['input']['alpha_gtm_container_id']);
        self::assertSame(['GTM-A'], $data['gtmActiveBySite']['alpha']);
        self::assertSame(['G-B'], $data['ga4ActiveBySite']['beta']);
        $dom = HTMLDocument::createFromString('<!doctype html><html><body>' . $this->render('analytics', $data) . '</body></html>');
        self::assertSame('GTM-DRAFT', $dom->querySelector('#alpha_gtm_container_id')->getAttribute('value'));
        self::assertSame('G-B', $dom->querySelector('#beta_ga4_measurement_id')->getAttribute('value'));
        self::assertSame(4, $dom->querySelectorAll('input[name^="_sseo_settings_versions["]')->length);
        self::assertStringContainsString('(alpha)', $dom->querySelector('dt')->textContent);
    }

    /** A stale untouched third field refreshes on conflict instead of becoming a retry overwrite. @since 1.4.0 */
    public function testUntouchedConcurrentValueRefreshesOnRetry(): void
    {
        $this->seed(['paginates_get' => 'page', 'manage_www' => 0, 'noindex_get' => ['search']]);
        $form = $this->form('configure');
        $this->seed(['paginates_get' => 'Concurrent', 'manage_www' => 2, 'noindex_get' => ['filter']]);
        $this->save('configure', array_replace($form['input'], ['paginates_get' => 'Draft']), $form['versions']);
        $this->request(); $fresh = $this->form('configure');
        self::assertSame('2', $fresh['input']['manage_www']); self::assertSame('filter', $fresh['input']['noindex_get']);
        $this->save('configure', $fresh['input'], $fresh['versions']);
        $saved = (new SettingsFileWriter())->snapshot($this->path);
        self::assertSame(2, $saved['manage_www']); self::assertSame(['filter'], $saved['noindex_get']);
        self::assertSame('Draft', $saved['paginates_get']); self::assertSame(1, $this->clears);
    }

    /** A malformed saved config produces a fixed read error before rendering or filesystem writes. @since 1.4.0 */
    public function testSnapshotReadFailure(): void
    {
        $this->seed(['paginates_get' => 'page']); file_put_contents($this->path, '<?php return false;');
        try { $this->controller->configure(); self::fail('Invalid saved config must not render a baseline.'); }
        catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $exception) {
            self::assertSame('sSeo::global.settings_read_failed', $exception->getMessage());
        }
        self::assertSame('<?php return false;', file_get_contents($this->path));
        self::assertFileDoesNotExist($this->path . '.lock'); self::assertCount(1, Transport::$diagnostics);
        self::assertSame(0, $this->clears);
    }

    /** Invalid-ID drafts retain only edits and render literal input/current values with no HTML breakout. @since 1.4.0 */
    public function testAnalyticsEscapingAndInvalidDraft(): void
    {
        $literal = '\"><script id="saved-breakout">x</script>&';
        $this->seed(['gtm_container_id' => $literal, 'ga4_measurement_id' => 'G-OLD']);
        $old = $this->controller->analytics()['settingsForm'];
        $draft = '\"><script id="draft-breakout">y</script>&';
        $this->save('analytics', ['gtm_container_id' => $draft, 'ga4_measurement_id' => 'G-OLD'], $old['versions']);
        self::assertSame(['sseo_settings_draft' => ['analytics' => ['gtm_container_id' => $draft]]], $this->session->getOldInput());
        self::assertSame('sSeo::global.analytics_invalid_ids', $this->session->get('error'));
        $this->request(); $data = $this->controller->analytics();
        $html = $this->render('analytics', $data);
        $dom = HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>');
        self::assertSame($draft, $dom->querySelector('#gtm_container_id')->getAttribute('value'));
        self::assertSame($literal, $dom->querySelector('dd')->textContent);
        self::assertSame(0, $dom->querySelectorAll('script')->length);
        self::assertSame($data['settingsForm']['versions']['gtm_container_id'], $dom->querySelector('input[name="_sseo_settings_versions[gtm_container_id]"]')->getAttribute('value'));
        self::assertFileDoesNotExist($this->path . '.lock'); self::assertSame(0, $this->clears);
    }

    /** Configure restores flags, empty lists and enums in the actual input/select markup. @since 1.4.0 */
    public function testConfigureDraftMarkup(): void
    {
        $this->seed(['redirects_enabled' => 1, 'manage_www' => 2, 'noindex_get' => ['search']]);
        $this->session->flashInput(['sseo_settings_draft' => ['configure' => ['redirects_enabled' => false, 'manage_www' => '0', 'noindex_get' => '', 'meta_tags_mode' => 'fill']]]);
        $data = $this->controller->configure(); $html = $this->render('configure', $data);
        $dom = HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>');
        self::assertSame('0', $dom->querySelector('#redirects_enabled')->getAttribute('value'));
        self::assertFalse($dom->querySelector('[data-target="redirects_enabled"]')->hasAttribute('checked'));
        self::assertSame('0', $dom->querySelector('#manage_www option[selected]')->getAttribute('value'));
        self::assertSame('fill', $dom->querySelector('#meta_tags_mode option[selected]')->getAttribute('value'));
        self::assertSame('', $dom->querySelector('#noindex_get')->getAttribute('value'));
    }

    /** Capture the production snapshot helper with the same immutable defaults and optional site context. @since 1.4.0 */
    private function form(string $editor, array $sites = []): array
    {
        return (new \ReflectionMethod(sSeoController::class, 'settingsForm'))->invoke($this->controller, $editor, $sites);
    }
    /** Publish fixture state atomically without generating user success/cache signals. @since 1.4.0 */
    private function seed(array $values): void { (new SettingsFileWriter())->update($this->path, static fn() => '<?php return ' . var_export($values, true) . ';'); if (is_file($this->path . '.lock')) { unlink($this->path . '.lock'); } }
    /** Bind POST-only values and private real session, with hostile query fields that must be ignored. @since 1.4.0 */
    private function request(?array $body = null): void
    {
        Context::$request = Request::create('/sseo/configure?paginates_get=QueryOnly&_sseo_settings_versions=wrong', $body === null ? 'GET' : 'POST', $body ?? []);
        Context::$request->setLaravelSession($this->session);
    }
    /** Enter actual guarded update methods with explicit editor baseline metadata. @since 1.4.0 */
    private function save(string $editor, array $input, mixed $versions): RedirectResponse
    {
        $this->request($input + ['_token' => 'never-flash', '_sseo_settings_versions' => $versions]);
        return $this->controller->{'update' . ucfirst($editor)}();
    }
    /** Compile the actual complete content/partial, replacing only external layout, routing and translation services. @since 1.4.0 */
    private function render(string $editor, array $data): string
    {
        extract($data);
        $source = explode("@section('content')", file_get_contents(dirname(__DIR__, 2) . '/views/' . $editor . 'Tab.blade.php'), 2)[1];
        $source = substr($source, 0, strrpos($source, '@endsection'));
        $source = str_replace("@include('sSeo::settingsFormState')", file_get_contents(dirname(__DIR__, 2) . '/views/settingsFormState.blade.php'), $source);
        $source = str_replace(['evo()', "sSeo::route('sSeo.u" . $editor . "')", '@csrf', '__('],
            ['\\Seiger\\sSeo\\Tests\\Fixtures\\ResourceSeo\\Context::$core', "'/fixture'", '<input type="hidden" name="_token" value="fixture">', '\\Seiger\\sSeo\\Controllers\\__('], $source);
        $blade = new BladeCompiler(new Filesystem(), $this->root);
        $blade->directive('foreach', static fn($expression) => '<?php foreach (' . $expression . '): ?>');
        $blade->directive('endforeach', static fn() => '<?php endforeach; ?>');
        $blade->directive('lang', static fn($expression) => '<?php echo e(\\Seiger\\sSeo\\Controllers\\__(' . $expression . ')); ?>');
        $compiled = $blade->compileString($source);
        $level = ob_get_level(); ob_start();
        try { eval('?>' . $compiled); return ob_get_clean(); }
        finally { while (ob_get_level() > $level) { ob_end_clean(); } }
    }
}

/** Inert registered sites for the child-only GET rendering path. @since 1.4.0 */
class SettingsFormSites
{
    /** Return fixed registrations without a database or optional multisite package. @since 1.4.0 */
    public static function all(): \Illuminate\Support\Collection
    {
        return new \Illuminate\Support\Collection([(object)['key' => 'alpha', 'site_name' => 'Alpha'], (object)['key' => 'beta', 'site_name' => 'Beta']]);
    }
}
