<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use EvolutionCMS\Core;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\View\Compilers\BladeCompiler;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\TemplateSettings;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';
if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

/** Exercise real Templates GET/POST, transactions, session drafts and Blade with memory-only DB/session services. @since 1.4.0 */
class TemplateConflictEditorTest extends TestCase
{
    private const TITLE = 'sseo_meta_title_document_base';
    private const DESCRIPTION = 'sseo_meta_description_document_base';
    private const KEYWORDS = 'sseo_meta_keywords_document_base';
    private SQLiteConnection $db;
    private Store $session;
    private sSeoController $controller;
    private array $previous;
    private array $writes = [];
    private int $clears = 0;
    private array $languages = ['base'];
    private bool $commerce = false;

    /** Bind a prefixed Core-shaped table and real named GET redirect without booting the application. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->previous = [DB::getFacadeRoot(), Context::$core, Context::$request, Transport::$redirector, Transport::$settings];
        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'templates_', ['driver' => 'sqlite']); DB::swap($this->db);
        $this->db->statement('CREATE TABLE templates_system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->seed([self::TITLE => 'Old title', self::DESCRIPTION => 'Old description', self::KEYWORDS => 'Old keywords', 'site_name' => 'Keep site']);
        $this->session = new Store('sseo-template-conflicts', new ArraySessionHandler(120)); $this->session->start();
        $core = $this->createMock(Core::class); $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(42); $core->method('hasPermission')->willReturn(1);
        $core->method('getConfig')->willReturnCallback(fn($key, $default = null) => match ($key) {
            'sseo_pro' => true, 'check_sCommerce' => $this->commerce,
            self::TITLE => 'Stale config cache', default => $default,
        });
        $core->method('setConfig')->willReturnCallback(function (string $key, string $value): void {
            self::assertSame(0, $this->db->transactionLevel());
            self::assertSame($value, $this->db->table('system_settings')->where('setting_name', $key)->value('setting_value'));
            $this->writes[$key] = $value;
        });
        $core->method('clearCache')->with('full')->willReturnCallback(function (): void { self::assertSame(0, $this->db->transactionLevel()); $this->clears++; });
        Context::$core = $core; Transport::$settings = [];
        $this->controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['templateLanguages', 'textEditor', 'view'])->getMock();
        $this->controller->method('templateLanguages')->willReturnCallback(fn() => $this->languages);
        $this->controller->method('textEditor')->willReturn('inert editor');
        $this->controller->method('view')->willReturnCallback(static fn($view, $data) => $data);
        $this->request();
    }

    /** Restore facade/identity/redirect services so neighboring Unit cases remain independent. @since 1.4.0 */
    protected function tearDown(): void
    {
        $this->db->disconnect(); [$db, Context::$core, Context::$request, Transport::$redirector, Transport::$settings] = $this->previous;
        DB::swap($db);
    }

    /** Full stale forms merge independent user edits while leaving unchanged siblings and server settings intact. @since 1.4.0 */
    public function testIndependentFullFormsMerge(): void
    {
        $a = $this->controller->templates()['settingsForm']; $b = $this->controller->templates()['settingsForm'];
        self::assertSame('Old title', $a['input'][self::TITLE]);
        $this->submit(array_replace($a['input'], [self::TITLE => 'Title A']), $a['versions']);
        $this->submit(array_replace($b['input'], [self::DESCRIPTION => 'Description B']), $b['versions']);
        self::assertSame('Title A', $this->rows()[self::TITLE]); self::assertSame('Description B', $this->rows()[self::DESCRIPTION]);
        self::assertSame('Old keywords', $this->rows()[self::KEYWORDS]); self::assertSame('Keep site', $this->rows()['site_name']);
        self::assertSame([self::TITLE => 'Title A', self::DESCRIPTION => 'Description B'], $this->writes); self::assertSame(2, $this->clears);
    }

    /** Any overlap rejects all edits, survives the real Store redirect and explicitly retries against fresh state. @since 1.4.0 */
    public function testConflictDraftFreshSiblingsAndRetry(): void
    {
        $old = $this->controller->templates()['settingsForm'];
        $this->seed([self::TITLE => 'Concurrent title', self::KEYWORDS => 'Concurrent keywords']); $before = $this->rows();
        $input = array_replace($old['input'], [self::TITLE => 'My title', self::DESCRIPTION => 'My description']);
        $response = $this->submit($input, $old['versions']);
        self::assertSame(303, $response->getStatusCode()); self::assertSame('/sseo/templates', $response->getTargetUrl());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('sSeo::global.templates_conflict', $this->session->get('error'));
        self::assertSame($before, $this->rows()); self::assertSame([], $this->writes); self::assertSame(0, $this->clears);
        self::assertSame(['sseo_settings_draft' => ['templates' => [self::TITLE => 'My title', self::DESCRIPTION => 'My description']]], $this->session->getOldInput());
        $this->session->save(); self::assertTrue($this->session->start()); $this->request();
        $form = $this->controller->templates()['settingsForm'];
        self::assertSame('My title', $form['input'][self::TITLE]); self::assertSame('Concurrent title', $form['current'][self::TITLE]);
        self::assertSame('Concurrent keywords', $form['input'][self::KEYWORDS]);
        self::assertNotSame($old['versions'][self::TITLE], $form['versions'][self::TITLE]);
        $this->submit($form['input'], $form['versions']);
        self::assertSame('My title', $this->rows()[self::TITLE]); self::assertSame('My description', $this->rows()[self::DESCRIPTION]);
        self::assertSame('Concurrent keywords', $this->rows()[self::KEYWORDS]); self::assertSame(1, $this->clears);
    }

    /** Legacy/malformed metadata retains validated de-seeded POST text and performs no SQL. @since 1.4.0 */
    #[DataProvider('legacyVersions')]
    public function testMissingBaselinePreservesInputWithoutSql(mixed $versions): void
    {
        $this->db->enableQueryLog();
        $this->submit([self::TITLE => EVO_SANITIZE_SEED . "\nMy literal [[NeverRun]]", self::DESCRIPTION => ''], $versions);
        self::assertSame([], $this->db->getQueryLog());
        self::assertSame(['sseo_settings_draft' => ['templates' => [self::TITLE => "\nMy literal [[NeverRun]]", self::DESCRIPTION => '']]], $this->session->getOldInput());
        self::assertSame('sSeo::global.templates_conflict', $this->session->get('error'));
        self::assertSame([], $this->writes); self::assertSame(0, $this->clears);
    }

    /** @return array<string,array{mixed}> Missing map, wrong types, absent field and malformed exact token. @since 1.4.0 */
    public static function legacyVersions(): array { return ['missing' => [null], 'scalar' => ['bad'], 'empty' => [[]], 'nested' => [[self::TITLE => []]], 'token' => [[self::TITLE => 'bad']]]; }

    /** No-op forms preserve absent rows/defaults and skip SQL/cache/config effects, including browser CRLF submissions. @since 1.4.0 */
    public function testNoOpDefaultsAndNewlines(): void
    {
        $this->db->table('system_settings')->where('setting_name', '!=', 'site_name')->delete();
        $form = $this->controller->templates()['settingsForm']; $this->db->enableQueryLog();
        $this->submit($form['input'], $form['versions']); self::assertSame([], $this->db->getQueryLog());
        self::assertSame(['site_name' => 'Keep site'], $this->rows());
        $raw = "\n[*pagetitle*]\r\n[[NeverRun]]\rКиїв"; $this->seed([self::TITLE => $raw]); $this->request();
        $form = $this->controller->templates()['settingsForm']; $this->db->flushQueryLog();
        $this->submit([self::TITLE => EVO_SANITIZE_SEED . str_replace(["\r\n", "\r"], "\n", $raw)], $form['versions']);
        self::assertSame([], $this->db->getQueryLog()); self::assertSame($raw, $this->rows()[self::TITLE]);
        self::assertSame([], $this->writes); self::assertSame(0, $this->clears);
    }

    /** A saved NUL cannot emit invalid HTML or turn a browser-normalized untouched textarea into a write. @since 1.4.0 */
    public function testStoredNulRendersAndRemainsUnchanged(): void
    {
        $raw = "Left\0Right\r\n"; $this->seed([self::TITLE => $raw]);
        $data = $this->controller->templates(); $dom = $this->render($data);
        $shown = $dom->querySelector('#' . self::TITLE)->textContent;
        self::assertSame("Left\u{FFFD}Right\n", $shown);
        $this->db->enableQueryLog(); $this->submit([self::TITLE => $shown], $data['settingsForm']['versions']);
        self::assertSame([], $this->db->getQueryLog()); self::assertSame($raw, $this->rows()[self::TITLE]);
        self::assertSame([], $this->writes); self::assertSame(0, $this->clears);
    }

    /** Presence matters even if a newly inserted row equals the missing-row display default. @since 1.4.0 */
    public function testAbsentRowConflictAndExplicitEmptyOrZero(): void
    {
        $this->db->table('system_settings')->where('setting_name', self::TITLE)->delete();
        $old = $this->controller->templates()['settingsForm'];
        $this->seed([self::TITLE => $old['input'][self::TITLE]]);
        $this->submit([self::TITLE => 'New title'], $old['versions']); self::assertSame(0, $this->clears);
        self::assertSame($old['input'][self::TITLE], $this->rows()[self::TITLE]);
        $this->session->flashInput([]); $this->request(); $fresh = $this->controller->templates()['settingsForm'];
        $this->submit([self::TITLE => '', self::KEYWORDS => '0'], $fresh['versions']);
        $this->request(); $saved = $this->controller->templates()['settingsForm'];
        self::assertSame('', $saved['current'][self::TITLE]); self::assertSame('0', $saved['current'][self::KEYWORDS]);
        self::assertSame(1, $this->clears);
    }

    /** Registered locales/modules share keys and labels; omitted languages and flat/foreign drafts are retained/ignored. @since 1.4.0 */
    public function testLocaleCommerceAndDraftIsolation(): void
    {
        $this->languages = ['base', 'pt_BR']; $this->commerce = true;
        $keys = TemplateSettings::keys($this->languages, true);
        $this->seed(['sseo_meta_title_product_pt_BR' => 'Product title']);
        $this->session->flashInput([self::TITLE => 'flat poison', 'sseo_settings_draft' => ['configure' => [self::TITLE => 'foreign poison']]]);
        $form = $this->controller->templates()['settingsForm']; self::assertCount(18, $form['input']); self::assertSame('Old title', $form['input'][self::TITLE]);
        $this->submit(['sseo_meta_title_product_pt_BR' => 'Updated product'], $form['versions'] + ['unposted' => []]);
        self::assertSame('Updated product', $this->rows()['sseo_meta_title_product_pt_BR']); self::assertSame('Old title', $this->rows()[self::TITLE]);
        $this->request(); $data = $this->controller->templates();
        $dom = $this->render($data); self::assertSame(18, $dom->querySelectorAll('textarea')->length);
        self::assertSame('Updated product', $dom->querySelector('#sseo_meta_title_product_pt_BR')->textContent);
        self::assertSame($keys, array_keys($data['settingsForm']['versions']));
    }

    /** Draft/current text is literal HTML RCDATA/text, with leading newlines preserved and fresh hidden versions. @since 1.4.0 */
    public function testConflictMarkupEscapesAndPreservesText(): void
    {
        $old = $this->controller->templates()['settingsForm'];
        $current = "Current </dd><script id=\"current-breakout\">x</script>&";
        $draft = "\nДопис </textarea><script id=\"draft-breakout\">y</script> &amp; [[NeverRun]]\r\n";
        $this->seed([self::TITLE => $current]); $this->submit([self::TITLE => $draft], $old['versions']);
        $this->request(); $data = $this->controller->templates(); $dom = $this->render($data);
        self::assertSame(str_replace("\r\n", "\n", $draft), $dom->querySelector('#' . self::TITLE)->textContent);
        self::assertSame($current, $dom->querySelector('dd')->textContent); self::assertSame(0, $dom->querySelectorAll('script')->length);
        self::assertStringContainsString('Meta Title', $dom->querySelector('dt')->textContent);
        self::assertSame($data['settingsForm']['versions'][self::TITLE], $dom->querySelector('input[name="_sseo_settings_versions[' . self::TITLE . ']"]')->getAttribute('value'));
        self::assertNotSame($old['versions'][self::TITLE], $data['settingsForm']['versions'][self::TITLE]);
    }

    /** Unknown ordinary fields remain 422 even alongside valid concurrency metadata, before writer queries. @since 1.4.0 */
    public function testUnknownFieldStillRejected(): void
    {
        $versions = $this->controller->templates()['settingsForm']['versions']; $this->db->enableQueryLog();
        try { $this->submit([self::TITLE => 'allowed', 'sseo_pro' => '0'], $versions); self::fail('Unknown field admitted.'); }
        catch (UnprocessableEntityHttpException $exception) { self::assertSame(422, $exception->getStatusCode()); }
        self::assertSame([], $this->db->getQueryLog()); self::assertSame([], $this->writes); self::assertSame(0, $this->clears);
    }

    /** Saved invalid UTF-8 cannot manufacture a baseline or render an editable snapshot. @since 1.4.0 */
    public function testMalformedSavedTextFailsClosed(): void
    {
        $this->seed([self::TITLE => "bad\xffUTF8"]);
        $this->expectException(UnprocessableEntityHttpException::class); $this->expectExceptionMessage('sSeo::global.templates_read_failed');
        $this->controller->templates();
    }

    /** Bind only controlled method/body and the same real session; hostile query fields cannot enter drafts. @since 1.4.0 */
    private function request(?array $body = null): void
    {
        Context::$request = Request::create('https://poisoned.test/sseo/templates?sseo_pro=0&' . self::TITLE . '=QueryOnly&_sseo_settings_versions=bad', $body === null ? 'GET' : 'POST', $body ?? []);
        Context::$request->setLaravelSession($this->session);
        $routes = new RouteCollection(); $route = new Route(['GET'], '/sseo/templates', static fn() => null); $route->name('sSeo.templates'); $routes->add($route);
        Transport::$redirector = new Redirector(new UrlGenerator($routes, Context::$request)); Transport::$redirector->setSession($this->session);
    }
    /** Enter the production action with explicit version metadata and an excluded CSRF field. @since 1.4.0 */
    private function submit(array $input, mixed $versions): RedirectResponse
    {
        $this->request($input + ['_token' => 'must-not-flash', '_sseo_settings_versions' => $versions]);
        return $this->controller->updateTemplates();
    }
    /** Seed only this memory table without invoking CMS cache/config side effects. @since 1.4.0 */
    private function seed(array $rows): void { foreach ($rows as $key => $value) { $this->db->table('system_settings')->updateOrInsert(['setting_name' => $key], ['setting_value' => $value]); } }
    /** Obtain a stable exact view of saved settings for retention assertions. @since 1.4.0 */
    private function rows(): array { return $this->db->table('system_settings')->orderBy('setting_name')->pluck('setting_value', 'setting_name')->all(); }
    /** Render the full production content/partial with layout/assets/translation services kept inert. @since 1.4.0 */
    private function render(array $data): HTMLDocument
    {
        extract($data);
        $source = explode("@section('content')", file_get_contents(dirname(__DIR__, 2) . '/views/templatesTab.blade.php'), 2)[1];
        $source = substr($source, 0, strrpos($source, '@endsection'));
        $source = str_replace("@include('sSeo::settingsFormState')", file_get_contents(dirname(__DIR__, 2) . '/views/settingsFormState.blade.php'), $source);
        $source = str_replace(['evo()', "sSeo::route('sSeo.utemplates')", '@csrf', '__('],
            ['\\Seiger\\sSeo\\Tests\\Fixtures\\ResourceSeo\\Context::$core', "'/fixture'", '<input type="hidden" name="_token" value="fixture">', '\\Seiger\\sSeo\\Controllers\\__('], $source);
        $blade = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $blade->directive('foreach', static fn($expression) => '<?php foreach (' . $expression . '): ?>');
        $blade->directive('endforeach', static fn() => '<?php endforeach; ?>');
        $blade->directive('lang', static fn($expression) => '<?php echo e(\\Seiger\\sSeo\\Controllers\\__(' . $expression . ')); ?>');
        $compiled = $blade->compileString($source); $level = ob_get_level(); ob_start();
        try { eval('?>' . $compiled); $html = ob_get_clean(); }
        finally { while (ob_get_level() > $level) { ob_end_clean(); } }
        return HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>');
    }
}
