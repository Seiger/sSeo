<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\TemplateSettings;
use Seiger\sSeo\Support\SettingsFormState;
use Seiger\sSeo\Support\TemplateSettingsWriter;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

if (!defined('EVO_SANITIZE_SEED')) {
    define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__');
}

/**
 * Execute the real template GET/POST controller against prefixed SQLite memory.
 *
 * Core construction, rendering, translation and back-navigation are inert doubles;
 * authorization, body validation, de-seeding, SQL and transaction behavior are real.
 *
 * @since 1.4.0
 */
class GlobalTemplateWriteTest extends TestCase
{
    private SQLiteConnection $connection;
    private array $previous;
    private array $configWrites = [];
    private array $cacheCalls = [];

    /**
     * Supply a disposable settings table and restoreable fixture context.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [DB::getFacadeRoot(), Schema::getFacadeRoot(), Context::$core, Context::$request];
        $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'templates_test_');
        DB::swap($this->connection);
        Schema::swap($this->connection->getSchemaBuilder());
        Schema::create('system_settings', static function (Blueprint $table): void {
            $table->string('setting_name', 50)->primary();
            $table->text('setting_value')->nullable();
        });
        DB::table('system_settings')->insert([
            ['setting_name' => 'sseo_meta_title_document_base', 'setting_value' => 'Original title'],
            ['setting_name' => 'sseo_meta_description_document_base', 'setting_value' => 'Original description'],
            ['setting_name' => 'sseo_pro', 'setting_value' => '1'],
            ['setting_name' => 'site_name', 'setting_value' => 'Original site'],
        ]);
        Context::$core = $this->core();
        Context::$request = Request::create('/sseo/templates', 'POST');
        Transport::$settings = [];
        Transport::$flash = [];
    }

    /**
     * Restore all facade/context state without a site DB or real session.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $this->connection->disconnect();
        [$db, $schema, $core, $request] = $this->previous;
        DB::swap($db);
        Schema::swap($schema);
        Context::$core = $core;
        Context::$request = $request;
        Transport::$settings = [];
        Transport::$flash = [];
    }

    /**
     * Every invalid POST leaves all settings, config and cache effects untouched.
     *
     * @param array $payload Submitted body.
     * @since 1.4.0
     */
    #[DataProvider('invalidPosts')]
    public function testInvalidPostHasNoEffects(array $payload): void
    {
        $before = DB::table('system_settings')->orderBy('setting_name')->get()->all();
        Context::$request = Request::create('/sseo/templates', 'POST', $payload);
        try {
            (new sSeoController())->updateTemplates();
            $this->fail('An invalid global template POST was saved.');
        } catch (UnprocessableEntityHttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertSame('sSeo::global.templates_invalid', $exception->getMessage());
        }
        $this->assertEquals($before, DB::table('system_settings')->orderBy('setting_name')->get()->all());
        $this->assertSame([], $this->configWrites);
        $this->assertSame([], $this->cacheCalls);
        $this->assertSame([], Transport::$flash);
    }

    /**
     * Cover forbidden settings, unsupported modules/locales and mixed-value batches.
     *
     * @return array<string, array{array}> Invalid direct controller requests.
     * @since 1.4.0
     */
    public static function invalidPosts(): array
    {
        return [
            'feature switch' => [['sseo_pro' => '0']],
            'unknown sseo key' => [['sseo_unknown' => 'created']],
            'snippet policy' => [['template_snippet_allowlist' => ['Allowed']]],
            'mixed snippet policy' => [['sseo_meta_title_document_base' => 'changed', 'template_snippet_allowlist' => ['Allowed']]],
            'unknown locale' => [['sseo_meta_title_document_zz' => 'changed']],
            'disabled product' => [['sseo_meta_title_product_base' => 'changed']],
            'unknown type' => [['sseo_meta_title_article_base' => 'changed']],
            'array value' => [['sseo_meta_title_document_base' => ['changed']]],
            'mixed unknown key' => [['sseo_meta_title_document_base' => 'changed', 'sseo_pro' => '0']],
            'mixed invalid value' => [['sseo_meta_title_document_base' => 'changed', 'sseo_meta_description_document_base' => ['bad']]],
            'invalid UTF8' => [['sseo_meta_title_document_base' => "bad\xffUTF8"]],
            'empty body' => [[]],
        ];
    }

    /**
     * Denial works even when a caller bypasses route middleware.
     *
     * @param bool $pro PRO feature state.
     * @param array $permissions Effective mgr permission keys.
     * @since 1.4.0
     */
    #[DataProvider('deniedAccess')]
    public function testDirectGetAndPostAuthorizeBeforeEffects(bool $pro, array $permissions): void
    {
        Context::$core = $this->core($permissions, $pro);
        Context::$request = Request::create('/sseo/templates', 'POST', ['sseo_meta_title_document_base' => 'changed']);
        $this->connection->enableQueryLog();
        foreach (['templates', 'updateTemplates'] as $method) {
            try {
                (new sSeoController())->{$method}();
                $this->fail('A controller bypassed its own template authorization.');
            } catch (AccessDeniedHttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame([], $this->connection->getQueryLog());
        $this->assertSame([], $this->configWrites);
        $this->assertSame([], $this->cacheCalls);
    }

    /**
     * Other edit/settings rights and PRO alone cannot grant global template access.
     *
     * @return array<string, array{bool, array}> Denied rights combinations.
     * @since 1.4.0
     */
    public static function deniedAccess(): array
    {
        return [
            'settings only' => [true, ['access_permissions', 'settings']],
            'files only' => [true, ['access_permissions', 'sseo.manage_files']],
            'resource editor only' => [true, ['access_permissions', 'edit_document', 'save_document']],
            'no manager access' => [true, ['sseo.manage_templates']],
            'no PRO' => [false, ['access_permissions', 'sseo.manage_templates']],
        ];
    }

    /**
     * Persist only allowed supplied keys, preserving literals and unsent settings.
     *
     * @since 1.4.0
     */
    public function testValidPartialUpdateAndClearing(): void
    {
        $body = ['_token' => 'fixture', 'sseo_meta_title_document_base' => '',
            'sseo_meta_keywords_document_base' => '0',
            'sseo_meta_description_document_base' => EVO_SANITIZE_SEED . "[*pagetitle*] [[NeverRun]]\nКиїв 🦅"];
        $body['_sseo_settings_versions'] = $this->versions(TemplateSettings::keys(['base'], false));
        Context::$request = Request::create('/sseo/templates?sseo_pro=0', 'POST', $body);
        (new sSeoController())->updateTemplates();
        $expected = ['sseo_meta_title_document_base' => '', 'sseo_meta_keywords_document_base' => '0',
            'sseo_meta_description_document_base' => "[*pagetitle*] [[NeverRun]]\nКиїв 🦅"];
        $this->assertSame($expected, $this->configWrites);
        foreach ($expected as $key => $value) {
            $this->assertSame($value, DB::table('system_settings')->where('setting_name', $key)->value('setting_value'));
        }
        $this->assertSame('1', DB::table('system_settings')->where('setting_name', 'sseo_pro')->value('setting_value'));
        $this->assertSame('Original site', DB::table('system_settings')->where('setting_name', 'site_name')->value('setting_value'));
        $this->assertSame(['full'], $this->cacheCalls);
        $this->assertSame(['success' => 'sSeo::global.success_updated'], Transport::$flash);
    }

    /**
     * Configured languages, rather than a POST locale, bound optional commerce keys.
     *
     * @since 1.4.0
     */
    public function testConfiguredLanguagesAndCommerceShareTheGetSchema(): void
    {
        Context::$core = $this->core(null, true, true);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['templateLanguages', 'textEditor', 'view'])->getMock();
        $controller->method('templateLanguages')->willReturn(['uk', 'en']);
        $controller->method('textEditor')->willReturn('inert editor');
        $controller->method('view')->willReturnCallback(static fn (string $view, array $data): array => $data);
        $get = $controller->templates();
        $keys = TemplateSettings::keys(['uk', 'en'], true);
        $this->assertSame($keys, $get['editor']);
        $this->assertSame(['uk', 'en'], $get['langs']);
        $body = array_fill_keys($keys, 'template');
        Context::$request = Request::create('/sseo/templates', 'POST', $body + ['_sseo_settings_versions' => $get['settingsForm']['versions']]);
        $controller->updateTemplates();
        $this->assertSame($body, $this->configWrites);
        $this->assertSame('Original title', DB::table('system_settings')->where('setting_name', 'sseo_meta_title_document_base')->value('setting_value'));
    }

    /**
     * The real language adapter reads sLang, ignoring submitted/query locale names.
     *
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConfiguredSLangAdapter(): void
    {
        require dirname(__DIR__) . '/Fixtures/TemplateLanguageProvider.php';
        Context::$core = $this->core(null, true, false, true);
        Context::$request = Request::create('/sseo/templates?lang=zz', 'POST', ['lang' => 'bad']);
        $method = new \ReflectionMethod(sSeoController::class, 'templateLanguages');
        $this->assertSame(['uk', 'en-US'], $method->invoke(new sSeoController()));
        $this->assertSame(1, \Seiger\sLang\Facades\sLang::$calls);
    }

    /**
     * A failing later statement rolls back earlier updates before config/cache changes.
     *
     * @since 1.4.0
     */
    public function testSqlFailureRollsBackTheBatchBeforeConfigEffects(): void
    {
        $this->connection->unprepared("CREATE TRIGGER reject_template BEFORE UPDATE ON templates_test_system_settings "
            . "WHEN NEW.setting_name = 'sseo_meta_title_document_base' BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
        $before = DB::table('system_settings')->orderBy('setting_name')->get()->all();
        Context::$request = Request::create('/sseo/templates', 'POST', ['sseo_meta_title_document_base' => 'changed',
            'sseo_meta_description_document_base' => 'rejected', '_sseo_settings_versions' => $this->versions(TemplateSettings::keys(['base'], false))]);
        try {
            (new sSeoController())->updateTemplates();
            $this->fail('The expected memory-only SQL failure was ignored.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture write failure', $exception->getMessage());
        }
        $this->assertEquals($before, DB::table('system_settings')->orderBy('setting_name')->get()->all());
        $this->assertSame([], $this->configWrites);
        $this->assertSame([], $this->cacheCalls);
        $this->assertSame([], Transport::$flash);
    }

    /** Capture the real primary row/default baselines for authorized legacy controller cases. @since 1.4.0 */
    private function versions(array $keys): array
    {
        return SettingsFormState::capture('templates', (new TemplateSettingsWriter($this->connection))->snapshot($keys), TemplateSettings::defaults($keys), $keys)['versions'];
    }

    /**
     * Supply effective rights and record configuration/cache effects after commit.
     *
     * @param array|null $permissions Effective mgr permission keys.
     * @param bool $pro PRO feature state.
     * @param bool $commerce Optional commerce feature state.
     * @param bool $multilingual Whether the optional sLang adapter is enabled.
     * @return Core Constructor-free CMS double.
     * @since 1.4.0
     */
    private function core(?array $permissions = null, bool $pro = true, bool $commerce = false, bool $multilingual = false): Core
    {
        $permissions ??= ['access_permissions', 'sseo.manage_templates'];
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn(true);
        $core->method('getLoginUserID')->with('mgr')->willReturn(42);
        $core->method('hasPermission')->willReturnCallback(function (string $key, string $context) use ($permissions): int {
            $this->assertSame('mgr', $context);
            return (int)in_array($key, $permissions, true);
        });
        $core->method('getConfig')->willReturnCallback(static fn (string $key, mixed $default = null): mixed =>
            ['sseo_pro' => $pro, 'check_sCommerce' => $commerce, 'check_sLang' => $multilingual][$key] ?? $default
        );
        $core->method('setConfig')->willReturnCallback(function (string $key, mixed $value): void {
            $this->assertSame(0, $this->connection->transactionLevel());
            $this->configWrites[$key] = $value;
        });
        $core->method('clearCache')->willReturnCallback(function (string $type): void {
            $this->assertSame(0, $this->connection->transactionLevel());
            $this->cacheCalls[] = $type;
        });
        return $core;
    }
}
