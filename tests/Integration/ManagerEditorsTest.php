<?php

namespace Seiger\sSeo\Tests\Integration;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Mechanisms\DataStore;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Http\Middleware\ManageSeoFiles;
use Seiger\sSeo\Http\Middleware\ManageSeoRedirects;
use Seiger\sSeo\Http\Middleware\ManageSeoSettings;
use Seiger\sSeo\Http\Middleware\ManageSeoTemplates;
use Seiger\sSeo\Livewire\MetaTemplatesEditor;
use Seiger\sSeo\Livewire\RobotsEditor;
use Seiger\sSeo\Livewire\SettingsForm;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\ManagerSettings;
use Seiger\sSeo\Tables\RedirectsTableData;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Run installed Evo UI and Livewire actions against temporary files and an in-memory DB. @since 2.0.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ManagerEditorsTest extends TestCase
{
    private Container $app;
    private Manager $db;
    private string $root;
    private array $rights = ['access_permissions', 'sseo.manage_settings', 'sseo.manage_files',
        'sseo.manage_redirects', 'sseo.manage_templates'];
    private bool $pro = true;
    private bool $multisite = false;

    /** Isolate all manager helpers, CMS paths and session state in this test process. @since 2.0.0 */
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Fixtures/ManagerRuntime.php';
        $this->root = sys_get_temp_dir() . '/sseo-editors-' . bin2hex(random_bytes(10)) . '/';
        mkdir($this->root, 0700);
        foreach (['EVO_BASE_PATH' => $this->root, 'EVO_CORE_PATH' => $this->root, 'EVO_STORAGE_PATH' => $this->root . 'storage/',
            'EVO_CLASS' => Core::class, 'IN_MANAGER_MODE' => false, 'EVO_SANITIZE_SEED' => '__fixture_seed__'] as $key => $value) {
            if (!defined($key)) { define($key, $value); }
        }
        self::assertSame($this->root, EVO_CORE_PATH);
        self::assertSame($this->root, EVO_BASE_PATH);
        $_SESSION = ['_token' => 'manager-test', 'mgrValidated' => 1];
        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);
        $this->app->singleton(DataStore::class);
        $translator = new Translator(new ArrayLoader(), 'en');
        $this->app->instance('translator', $translator);
        $this->app->instance('validator', new Factory($translator, $this->app));
        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app['config']['sseo'] = ['forms' => [
            'settings' => require dirname(__DIR__, 2) . '/config/settings/form.php',
            'analytics' => require dirname(__DIR__, 2) . '/config/analytics/form.php',
        ]];
        $core = $GLOBALS['evo'] = $this->createMock(Core::class);
        $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(7);
        $core->method('hasPermission')->willReturnCallback(fn ($name) => (int) in_array($name, $this->rights, true));
        $core->method('getConfig')->willReturnCallback(fn ($name, $default = null) => match ($name) {
            'sseo_pro' => $this->pro,
            'check_sMultisite' => $this->multisite,
            default => $default,
        });
        $core->method('make')->willReturnCallback(fn ($key, $parameters = []) => $this->app->make($key, $parameters));
        $this->post(['_token' => 'manager-test']);
    }

    /** Clean only the random root owned by this test case. @since 2.0.0 */
    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->root);
    }

    /** Set up an actual Livewire JSON body or a normal manager form POST. @since 2.0.0 */
    private function post(array $body, bool $json = true): void
    {
        $request = $json
            ? Request::create('/livewire/update', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR))
            : Request::create('/sseo/configure', 'POST', $body);
        $this->app->instance('request', $request);
    }

    /** Assert the failure code even if the callback would otherwise be a no-op. @since 2.0.0 */
    private function denied(int $status, callable $callback): void
    {
        try {
            $callback();
            self::fail('An unauthorized or invalid action succeeded.');
        } catch (HttpException $exception) {
            self::assertSame($status, $exception->getStatusCode());
        }
    }

    /** Exercise actual middleware and component access after rights are revoked. @since 2.0.0 */
    public function testRevokedRightsAndDisabledProBlockHydratedEditors(): void
    {
        $guards = ['configure' => new ManageSeoSettings(), 'robots' => new ManageSeoFiles(),
            'templates' => new ManageSeoTemplates(), 'redirects' => new ManageSeoRedirects()];
        foreach ($guards as $tab => $guard) {
            self::assertTrue(ManagerAccess::allows($tab));
            self::assertTrue($guard->handle(request(), static fn () => true));
        }
        $this->pro = false;
        self::assertFalse(ManagerAccess::allows('templates'));
        $this->pro = true;
        $this->rights = ['access_permissions'];
        foreach ($guards as $tab => $guard) {
            self::assertFalse(ManagerAccess::allows($tab));
            $this->denied(403, fn () => $guard->handle(request(), static fn () => true));
        }
        foreach ([new SettingsForm(), new MetaTemplatesEditor(), new RobotsEditor()] as $editor) {
            $this->denied(403, $editor->boot(...));
            $this->denied(403, $editor->save(...));
            self::assertNotEmpty((new \ReflectionProperty($editor, 'versions'))->getAttributes(Locked::class));
        }
        $table = new RedirectsTableData();
        $this->denied(403, $table->total(...));
        $this->denied(403, fn () => $table->saveModal([]));
        $this->denied(403, fn () => $table->deleteRow(1));
        $this->denied(403, fn () => (new sSeoController())->updateConfigure());
    }

    /** Exercise the real Core token matcher and POST decision on the protected routes. @since 2.0.0 */
    public function testManagerPostRequiresCoreCsrfToken(): void
    {
        $guard = new class extends \EvolutionCMS\Middleware\VerifyCsrfToken {
            protected function reject($request) { return 'rejected'; }
        };
        foreach (['modulesave', 'templates', 'robots', 'analytics', 'configure'] as $action) {
            foreach ([[], ['_token' => 'stale'], ['_token' => ['manager-test']], ['_token' => 'manager-test']] as $input) {
                $request = Request::create('/sseo/' . $action, 'POST', $input);
                $expected = ($input['_token'] ?? null) === 'manager-test' ? 'accepted' : 'rejected';
                self::assertSame($expected, $guard->handle($request, static fn () => 'accepted'));
            }
        }
    }

    /** Reject missing, malformed, stale and query-only tokens before any write. @since 2.0.0 */
    public function testLivewireCsrfGuard(): void
    {
        foreach ([[], ['_token' => 'wrong'], ['_token' => ['manager-test']], ['_token' => '']] as $body) {
            $this->post($body);
            request()->query->set('_token', 'manager-test');
            foreach ([new SettingsForm(), new MetaTemplatesEditor(), new RobotsEditor()] as $editor) {
                $this->denied(419, $editor->save(...));
            }
            $this->denied(419, fn () => (new RedirectsTableData())->deleteRow(1));
            request()->headers->set('X-CSRF-TOKEN', 'manager-test');
            if ($body === []) {
                ManagerAccess::requireWrite('configure');
            } else {
                $this->denied(419, fn () => ManagerAccess::requireWrite('configure'));
            }
        }
    }

    /** Validate the combined Evo UI form, per-field conflict detection and legacy POST checks. @since 2.0.0 */
    public function testEvoUiFormMergesOnlyEditedFieldsAndRejectsStaleOrForeignData(): void
    {
        $a = new SettingsForm();
        $b = new SettingsForm();
        $a->mount('sseo.settings');
        $b->mount('sseo.settings');
        $this->denied(403, fn () => (new SettingsForm())->mount('site_content'));
        $a->data['paginates_get'] = 'pages';
        $a->data['redirect_trusted_origins'] = ['https://foreign.example'];
        try {
            $a->save();
            self::fail('Controller-only settings entered the writable form.');
        } catch (ValidationException $exception) {
            self::assertFalse($a->saved);
            self::assertSame('page', (new ManagerSettings())->snapshot([])['input']['paginates_get']);
        }
        unset($a->data['redirect_trusted_origins']);
        $a->save();
        self::assertTrue($a->saved);
        $b->data['gtm_container_id'] = 'GTM-TEST1';
        $b->save();
        self::assertSame('pages', $b->data['paginates_get']);
        $a->data['gtm_container_id'] = 'GTM-STALE';
        try {
            $a->save();
            self::fail('Overwrote newer analytics IDs.');
        } catch (ValidationException $error) {
            self::assertFalse($a->saved);
            self::assertSame('GTM-STALE', $a->data['gtm_container_id']);
        }
        $this->post(['_token' => 'manager-test', 'paginates_get' => 'page2'], false);
        $this->denied(409, fn () => (new sSeoController())->updateConfigure());
        $this->post(['_token' => 'manager-test', 'redirect_trusted_origins' => ['https://other.example']], false);
        $this->denied(422, fn () => (new sSeoController())->updateConfigure());
        $state = (new ManagerSettings())->snapshot([]);
        self::assertSame('GTM-TEST1', $state['input']['gtm_container_id']);
        self::assertSame('pages', $state['input']['paginates_get']);
    }

    /** Re-read registered sites before publishing any of the submitted files or settings. @since 2.0.0 */
    public function testSiteRegistryChangesInvalidateOldFieldsBeforeAnyWrite(): void
    {
        require dirname(__DIR__) . '/Fixtures/RegisteredSites.php';
        $this->multisite = true;
        $form = new SettingsForm();
        $form->mount('sseo.settings');
        self::assertArrayNotHasKey('gtm_container_id', $form->data);
        self::assertArrayHasKey('beta_gtm_container_id', $form->data);
        $form->data['beta_gtm_container_id'] = 'GTM-BETA1';
        $form->data['alpha_ga4_measurement_id'] = 'G-ALPHA1';
        $form->save();
        self::assertTrue($form->saved);

        $editor = new RobotsEditor();
        $editor->mount();
        $editor->contents = ['alpha_robots' => 'Alpha', 'beta_robots' => 'Beta'];
        $editor->save();
        self::assertTrue($editor->saved);
        $editor->contents['alpha_robots'] = 'Do not publish';
        $editor->contents['beta_robots'] = 'Stale';
        file_put_contents(EVO_STORAGE_PATH . 'beta/robots.txt', 'Newer');
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertSame('Alpha', file_get_contents(EVO_STORAGE_PATH . 'alpha/robots.txt'));

        \Seiger\sMultisite\Models\sMultisite::$keys = ['alpha'];
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertSame('Newer', file_get_contents(EVO_STORAGE_PATH . 'beta/robots.txt'));
        $form->data['paginates_get'] = 'should_not_change';
        $form->data['beta_gtm_container_id'] = 'GTM-OTHER';
        try {
            $form->save();
            self::fail('Saved an unregistered site.');
        } catch (ValidationException $exception) {
            self::assertFalse($form->saved);
        }
        $saved = (new ManagerSettings())->snapshot(['alpha', 'beta']);
        self::assertSame('GTM-BETA1', $saved['input']['beta_gtm_container_id']);
        self::assertSame('G-ALPHA1', $saved['input']['alpha_ga4_measurement_id']);
        self::assertSame('page', $saved['input']['paginates_get']);
    }

    /** Publish one template event for a successful save and none for failed drafts. @since 2.0.0 */
    public function testTemplateEditorPreservesDraftAndRejectsForeignKeys(): void
    {
        $connection = $this->db->getConnection();
        $connection->statement('CREATE TABLE system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
        $editor = new MetaTemplatesEditor();
        $editor->mount();
        $key = 'sseo_meta_title_document_base';
        $editor->values[$key] = 'First';
        $editor->save();
        self::assertTrue($editor->saved);
        $editor->values['sseo_pro'] = '0';
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertSame(1, $connection->table('system_settings')->count());
        unset($editor->values['sseo_pro']);
        $connection->table('system_settings')->update(['setting_value' => 'Newer']);
        $editor->values[$key] = 'Draft';
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertSame('Draft', $editor->values[$key]);
        self::assertSame('Newer', $connection->table('system_settings')->value('setting_value'));
        self::assertSame([['name' => 'sSeo.TemplatesSaved', 'params' => []]],
            array_map(static fn ($event) => $event->serialize(), \Livewire\store($editor)->get('dispatched', [])));
    }

    /** Check file conflicts and the two Livewire notifications emitted only for a successful write. @since 2.0.0 */
    public function testRobotsEditorRejectsUnexpectedFieldsAndStaleText(): void
    {
        $editor = new RobotsEditor();
        $editor->mount();
        $editor->contents = ['robots' => 'First'];
        $editor->save();
        self::assertTrue($editor->saved);
        $editor->contents['target'] = 'custom.php';
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertFileDoesNotExist($this->root . 'custom.php');
        file_put_contents($this->root . 'robots.txt', 'Newer');
        $editor->contents = ['robots' => 'Draft'];
        $editor->save();
        self::assertFalse($editor->saved);
        self::assertSame('Draft', $editor->contents['robots']);
        self::assertSame('Newer', file_get_contents($this->root . 'robots.txt'));
        self::assertSame([
            ['name' => 'evo-ui:form.saved', 'params' => ['preset' => 'sseo.robots']],
            ['name' => 'sSeo.RobotsSaved', 'params' => []],
        ], array_map(static fn ($event) => $event->serialize(), \Livewire\store($editor)->get('dispatched', [])));
    }

    /** The Evo UI provider enforces its own values even without modal validation. @since 2.0.0 */
    public function testRedirectModalValidatesBeforePersistenceAndDeleteRequiresCsrf(): void
    {
        $db = $this->db->getConnection();
        $db->statement('CREATE TABLE s_redirects (id INTEGER PRIMARY KEY, old_url TEXT, new_url TEXT, type INTEGER, site_key TEXT, created_at TEXT, updated_at TEXT)');
        $table = new RedirectsTableData();
        $row = ['old_url' => '/old', 'new_url' => '/new', 'type' => '301', 'site_key' => 'all'];
        foreach (['new_url' => 'javascript:void(0)', 'type' => '301abc', 'site_key' => 'unregistered'] as $field => $value) {
            try {
                $table->saveModal([$field => $value] + $row);
                self::fail('Invalid redirect accepted.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('modalData.' . $field, $error->errors());
            }
        }
        self::assertSame(0, $table->total());
        $id = $table->saveModal($row);
        self::assertSame('old', $table->modalData($id)['old_url']);
        $this->post([]);
        $this->denied(419, fn () => $table->deleteRow($id));
        self::assertSame(1, $table->total());
        $this->post(['_token' => 'manager-test']);
        $table->deleteRow($id);
        self::assertSame(0, $table->total());
    }
}
