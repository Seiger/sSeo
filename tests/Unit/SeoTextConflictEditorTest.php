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
use Seiger\sSeo\Support\SeoTextFileWriter;
use Seiger\sSeo\Tests\Fixtures\Directories\Context;

require_once dirname(__DIR__) . '/Fixtures/DirectoryContext.php';

/** Run actual editor GET/POST bodies with real session draft persistence and production Blade boundaries. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SeoTextConflictEditorTest extends TestCase
{
    private string $root;
    private Store $session;

    /** Allocate private roots and replace only optional models, editor assets and final response transport. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-editor-conflict-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
        define('EVO_BASE_PATH', $this->root . '/'); define('EVO_STORAGE_PATH', $this->root . '/storage/');
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $source = str_replace(['namespace Seiger\\sSeo\\Controllers;', 'use Seiger\\sMultisite\\Models\\sMultisite;'],
            ['namespace Seiger\\sSeo\\Tests\\Fixtures\\Directories;', 'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteRegistry as sMultisite;'], $source);
        file_put_contents($this->root . '/Controller.php', $source); require $this->root . '/Controller.php';
        $this->session = new Store('sseo-conflict', new ArraySessionHandler(120)); $this->session->start();
        Context::$sites = [(object)['key' => 'alpha', 'site_name' => 'Alpha']];
        $this->core(false); $this->request('GET');
    }

    /** Remove only owned files and directories after the child-local session is no longer needed. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root);
    }

    /** Recover exact POST-only text, show the latest version safely, and accept an explicitly retried fresh form. @since 1.4.0 */
    #[DataProvider('editors')]
    public function testConflictDraftAndRetry(string $kind, bool $site): void
    {
        $this->core($site); $field = $site ? 'alpha_' . $kind : $kind;
        file_put_contents(EVO_BASE_PATH . $kind . '.txt', 'first version');
        $controller = $this->controller(); $data = $controller->$kind();
        $old = $data['fileSnapshots'][$field]; self::assertSame('first version', $old['input']); self::assertFalse($old['changed']);
        $current = "current </pre><script id=\"current-breakout\">literal</script>\n";
        $draft = "\nДопис </textarea><script id=\"draft-breakout\">literal</script> &amp; \$x\r\n";
        (new SeoTextFileWriter())->write(EVO_BASE_PATH, $kind . '.txt', $current);
        $this->request('POST', [$field => $draft, '_sseo_versions' => [$field => $old['version']], '_token' => 'must-not-flash', 'unknown' => 'must-not-flash']);
        $response = $controller->{'update' . ucfirst($kind)}();
        self::assertSame(303, $response->getStatusCode()); self::assertSame('/sseo/' . $kind, $response->getTargetUrl());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('sSeo::global.seo_file_conflict', $this->session->get('error'));
        self::assertSame(['sseo_text_draft' => [$kind => [$field => $draft]]], $this->session->getOldInput());
        self::assertSame($current, file_get_contents(EVO_BASE_PATH . $kind . '.txt'));
        if ($site) { self::assertFileDoesNotExist(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt'); }
        // Persist/reload the real Store, like a POST redirect followed by GET.
        $this->session->save(); self::assertTrue($this->session->start()); $this->request('GET');
        $reloaded = $controller->$kind(); $snapshot = $reloaded['fileSnapshots'][$field];
        self::assertSame($draft, $snapshot['input']); self::assertSame($current, $snapshot['content']); self::assertTrue($snapshot['changed']);
        self::assertNotSame($old['version'], $snapshot['version']);
        $html = $this->render($kind, $field, $reloaded['fileSnapshots']);
        $parsed = HTMLDocument::createFromString('<!doctype html><html><body>' . $html . '</body></html>');
        self::assertSame(str_replace(["\r\n", "\r"], "\n", $draft), $parsed->querySelector('textarea')->textContent);
        self::assertSame($current, $parsed->querySelector('pre')->textContent);
        self::assertSame(0, $parsed->querySelectorAll('script')->length);
        self::assertSame($snapshot['version'], $parsed->querySelector('input')->getAttribute('value'));
        $this->request('POST', [$field => $draft, '_sseo_versions' => [$field => $snapshot['version']]]);
        $response = $controller->{'update' . ucfirst($kind)}();
        self::assertSame('sSeo::global.success_updated', $this->session->get('success'));
        self::assertSame($draft, file_get_contents(($site ? EVO_STORAGE_PATH . 'alpha/' : EVO_BASE_PATH) . $kind . '.txt'));
    }

    /** Missing/malformed versions restore valid text and refuse writes before creating locks. @since 1.4.0 */
    #[DataProvider('legacyForms')]
    public function testMissingOrMalformedVersion(string $kind, mixed $versions): void
    {
        file_put_contents(EVO_BASE_PATH . $kind . '.txt', 'unchanged');
        $body = [$kind => 'retained draft']; if ($versions !== null) { $body['_sseo_versions'] = $versions; }
        $this->request('POST', $body); $this->controller()->{'update' . ucfirst($kind)}();
        self::assertSame('unchanged', file_get_contents(EVO_BASE_PATH . $kind . '.txt'));
        self::assertFileDoesNotExist(EVO_BASE_PATH . $kind . '.txt.lock');
        self::assertSame(['sseo_text_draft' => [$kind => [$kind => 'retained draft']]], $this->session->getOldInput());
        self::assertSame('sSeo::global.seo_file_conflict', $this->session->get('error'));
    }

    /** A later site's conflict preserves that site, earlier saves and all allowlisted draft fields explicitly. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testLaterSiteConflict(string $kind): void
    {
        $this->core(true); Context::$sites[] = (object)['key' => 'beta', 'site_name' => 'Beta'];
        $writer = new SeoTextFileWriter();
        foreach (['alpha', 'beta'] as $key) { $writer->write(EVO_STORAGE_PATH, $kind . '.txt', 'initial ' . $key, $key); }
        $controller = $this->controller(); $data = $controller->$kind();
        $versions = []; foreach ($data['fileSnapshots'] as $field => $snapshot) { $versions[$field] = $snapshot['version']; }
        $writer->write(EVO_STORAGE_PATH, $kind . '.txt', 'concurrent beta', 'beta');
        $fields = ['alpha_' . $kind => 'draft alpha', 'beta_' . $kind => 'draft beta'];
        $this->request('POST', $fields + ['_sseo_versions' => $versions]); $controller->{'update' . ucfirst($kind)}();
        self::assertSame('draft alpha', file_get_contents(EVO_STORAGE_PATH . 'alpha/' . $kind . '.txt'));
        self::assertSame('concurrent beta', file_get_contents(EVO_STORAGE_PATH . 'beta/' . $kind . '.txt'));
        self::assertSame(['sseo_text_draft' => [$kind => $fields]], $this->session->getOldInput());
        $this->request('GET'); $reloaded = $controller->$kind();
        self::assertFalse($reloaded['fileSnapshots']['alpha_' . $kind]['changed']);
        self::assertTrue($reloaded['fileSnapshots']['beta_' . $kind]['changed']);
    }

    /** Drafts from another editor or unrelated old-input fields never populate this editor. @since 1.4.0 */
    public function testDraftIsolationAndReadOnlyGet(): void
    {
        file_put_contents(EVO_BASE_PATH . 'robots.txt', 'saved robots'); chmod(EVO_BASE_PATH . 'robots.txt', 0444);
        $this->session->flashInput(['robots' => 'unrelated old input', 'sseo_text_draft' => ['llms' => ['robots' => 'foreign draft']]]);
        $data = $this->controller()->robots(); self::assertSame('saved robots', $data['fileSnapshots']['robots']['input']);
        self::assertFalse($data['fileSnapshots']['robots']['hasDraft']); self::assertFileDoesNotExist(EVO_BASE_PATH . 'robots.txt.lock');
        self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH);
    }

    /** @return iterable<string,array{string,bool}> Both editors in single-site and missing-site fallback contexts. @since 1.4.0 */
    public static function editors(): iterable
    {
        foreach (['robots', 'llms'] as $kind) { foreach ([false, true] as $site) { yield "$kind site=$site" => [$kind, $site]; } }
    }
    /** @return iterable<string,array{string,mixed}> Old forms and malformed version maps. @since 1.4.0 */
    public static function legacyForms(): iterable
    {
        foreach (['robots', 'llms'] as $kind) {
            foreach ([null, [], 'token', [$kind => []], [$kind => 'invalid'], ['foreign' => 'token']] as $index => $versions) { yield "$kind $index" => [$kind, $versions]; }
        }
    }
    /** @return array<string,array{string}> Both per-file batch paths. @since 1.4.0 */
    public static function kinds(): array { return ['robots' => ['robots'], 'llms' => ['llms']]; }

    /** Keep actual GET/POST bodies while bypassing only rich-editor assets, view layout and route transport. @since 1.4.0 */
    private function controller(): object
    {
        return new class extends \Seiger\sSeo\Tests\Fixtures\Directories\sSeoController {
            /** Return captured production view data for assertions before rendering the production form fragment. @since 1.4.0 */
            public function view(string $tpl, array $data = []) { return $data; }
            /** Avoid CMS rich-editor startup while leaving field selection intact. @since 1.4.0 */
            public function textEditor(string $ids, string $height = '500px', string $editor = ''): string { return ''; }
            /** Use a real RedirectResponse/Store with the already tested fixed GET303/no-store contract. @since 1.4.0 */
            protected function editorRedirect(string $name)
            {
                return (new RedirectResponse('/sseo/' . substr($name, strlen('sSeo.')), 303, ['Cache-Control' => 'no-store']))->setSession(Context::$request->session());
            }
        };
    }
    /** Give only explicit manager/global-file authority and optional site registration configuration. @since 1.4.0 */
    private function core(bool $site): void
    {
        $core = $this->createMock(Core::class); $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(42); $core->method('hasPermission')->willReturn(true);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => $key === 'check_sMultisite' ? $site : $default);
        Context::$core = $core;
    }
    /** Bind body and query separately, with a real session Store. @since 1.4.0 */
    private function request(string $method, array $body = []): void
    {
        Context::$request = Request::create('/sseo/files?robots=query-only&alpha_robots=query-only', $method, $body);
        Context::$request->setLaravelSession($this->session);
    }
    /** Compile the actual hidden version, textarea and current-text preview; replace only the translation label. @since 1.4.0 */
    private function render(string $kind, string $key, array $fileSnapshots): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/views/' . $kind . 'Tab.blade.php');
        self::assertSame(1, preg_match('~<input type="hidden".*?</textarea>\s*@if.*?@endif~s', $source, $match));
        $fragment = str_replace("@lang('sSeo::global.seo_file_current_text')", 'Current saved text', $match[0]);
        $compiled = (new BladeCompiler(new Filesystem(), $this->root))->compileString($fragment);
        $level = ob_get_level(); ob_start();
        try { eval('?>' . $compiled); return ob_get_clean(); }
        finally { while (ob_get_level() > $level) { ob_end_clean(); } }
    }
}
