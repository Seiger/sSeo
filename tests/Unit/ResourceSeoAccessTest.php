<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Saved;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Writer;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/**
 * Check inherited resource permissions and actual manager/event writer boundaries.
 *
 * Only prefixed SQLite memory tables, constructor-free Core doubles, and inert
 * view/sitemap adapters are used. No CMS, HTTP server, or configured DB is started.
 *
 * @since 1.4.0
 */
class ResourceSeoAccessTest extends TestCase
{
    private Manager $database;
    private Writer $writer;
    private array $previous;

    /**
     * Isolate all facade, Eloquent, and session state around a memory-only fixture.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [DB::getFacadeRoot(), Schema::getFacadeRoot(), Event::getFacadeRoot(),
            sSeo::getFacadeRoot(), Model::getConnectionResolver(), $_SESSION ?? null, Transport::$settings];
        Transport::$settings = [];
        $container = new Container();
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'seo_acl_']);
        Model::setConnectionResolver($this->database->getDatabaseManager());
        DB::swap($this->database->getDatabaseManager());
        Schema::swap($this->database->getConnection()->getSchemaBuilder());
        Event::swap(new Dispatcher($container));
        $this->writer = new Writer();
        sSeo::swap($this->writer);
        $_SESSION = ['mgrRole' => 2, 'mgrDocgroups' => [10], 'webDocgroups' => [20]];
        Context::$core = $this->core();
        Context::$request = Request::create('/sseo/modulesave', 'POST');
        Context::$rendered = [];

        Schema::create('site_content', static function (Blueprint $table): void {
            $table->integer('id')->primary();
            $table->integer('privatemgr');
            $table->integer('deleted')->default(0);
        });
        Schema::create('document_groups', static function (Blueprint $table): void {
            $table->integer('document');
            $table->integer('document_group');
        });
        foreach (['s_products', 's_articles'] as $table) {
            Schema::create($table, static function (Blueprint $schema): void { $schema->integer('id')->primary(); });
            DB::table($table)->insert(['id' => 42]);
        }
        Schema::create('s_seo', static function (Blueprint $table): void {
            $table->increments('seoid');
            $table->integer('resource_id');
            $table->string('resource_type');
            $table->string('domain_key')->default('default');
            $table->string('lang')->default('base');
            foreach (['meta_title', 'meta_description', 'meta_keywords', 'canonical_url', 'robots', 'changefreq'] as $field) {
                $table->text($field)->nullable();
            }
            $table->boolean('exclude_from_sitemap')->default(false);
            $table->decimal('priority', 2, 1)->default(0.5);
            $table->timestamps();
        });
        DB::table('site_content')->insert([
            ['id' => 7, 'privatemgr' => 0, 'deleted' => 0],
            ['id' => 42, 'privatemgr' => 1, 'deleted' => 0],
            ['id' => 99, 'privatemgr' => 1, 'deleted' => 0],
            ['id' => 100, 'privatemgr' => 0, 'deleted' => 1],
        ]);
        DB::table('document_groups')->insert([
            ['document' => 42, 'document_group' => 10], ['document' => 99, 'document_group' => 20],
        ]);
        foreach ([42, 99] as $id) {
            DB::table('s_seo')->insert(['resource_id' => $id, 'resource_type' => 'document', 'meta_title' => 'Original ' . $id]);
        }
        $source = file_get_contents(dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php');
        eval('namespace Seiger\sSeo\Tests\Fixtures\ResourceSeo; ' . substr($source, 5));
    }

    /**
     * Restore host-independent state even after a denied route or listener failure.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $this->database->getConnection()->disconnect();
        [ $db, $schema, $events, $seo, $resolver, $session, $settings ] = $this->previous;
        Transport::$settings = $settings;
        DB::swap($db);
        Schema::swap($schema);
        Event::swap($events);
        sSeo::swap($seo);
        if ($resolver === null) { Model::unsetConnectionResolver(); }
        else { Model::setConnectionResolver($resolver); }
        if ($session === null) { unset($_SESSION); }
        else { $_SESSION = $session; }
        Context::$core = null;
        Context::$request = null;
        Context::$rendered = [];
    }

    /**
     * Match document privacy for the selected ID, including manager-only groups.
     *
     * @param mixed $id Requested target.
     * @param bool $expected Whether the fixture editor owns this resource.
     * @since 1.4.0
     */
    #[DataProvider('documents')]
    public function testDocumentAclIsBoundToTheExactResource(mixed $id, bool $expected): void
    {
        $this->assertSame($expected, (new ResourceSeoAccess(Context::$core))->allows($id, 'document'));
    }

    /**
     * Cover public, private, missing, deleted, and malformed resource identities.
     *
     * @return array<string, array{mixed, bool}> Selected and malformed identities.
     * @since 1.4.0
     */
    public static function documents(): array
    {
        return ['public' => [7, true], 'own group' => [42, true], 'decimal ID' => ['42', true],
            'other and web-only group' => [99, false], 'deleted' => [100, false], 'missing' => [555, false],
            'zero' => [0, false], 'negative' => [-1, false], 'float' => [42.0, false],
            'array' => [[42], false], 'coercible string' => ['42-other', false], 'overflow' => [str_repeat('9', 40), false]];
    }

    /**
     * Missing credentials or edit/save permissions must deny before SEO access.
     *
     * @param bool $loggedIn Manager authentication result.
     * @param mixed $identity Manager session identity.
     * @param array $permissions Effective rights.
     * @since 1.4.0
     */
    #[DataProvider('deniedManagers')]
    public function testManagerBoundary(bool $loggedIn, mixed $identity, array $permissions): void
    {
        $policy = new ResourceSeoAccess($this->core($loggedIn, $identity, $permissions));
        $this->assertFalse($policy->allows(7, 'document'));
    }

    /**
     * Supply denied manager contexts independently of any resource visibility.
     *
     * @return array<string, array{bool, mixed, array}> Missing identity/rights cases.
     * @since 1.4.0
     */
    public static function deniedManagers(): array
    {
        $all = ['access_permissions', 'edit_document', 'save_document'];
        return ['anonymous' => [false, 4, $all], 'CLI without manager ID' => [true, false, $all],
            'malformed manager ID' => [true, '4-other', $all], 'web-only' => [false, 4, $all],
            'no manager access' => [true, 4, ['edit_document', 'save_document']],
            'no edit' => [true, 4, ['access_permissions', 'save_document']],
            'no save' => [true, 4, ['access_permissions', 'edit_document']],
            'SEO file permission only' => [true, 4, ['access_permissions', 'sseo.manage_files']]];
    }

    /**
     * The CMS administrator's document-group bypass never bypasses action rights.
     *
     * @since 1.4.0
     */
    public function testAdministratorStillNeedsEditAndSavePermissions(): void
    {
        $_SESSION['mgrRole'] = 1;
        $this->assertTrue((new ResourceSeoAccess(Context::$core))->allows(99, 'document'));
        $this->assertFalse((new ResourceSeoAccess($this->core(true, 1, ['access_permissions'])))->allows(99, 'document'));
    }

    /**
     * A private document needs a matching manager group even when other docs are public.
     *
     * @since 1.4.0
     */
    public function testEmptyAndMalformedManagerGroupsDoNotGrantPrivateAccess(): void
    {
        foreach ([[], ['20 OR 1=1'], [null, false, 20.5]] as $groups) {
            $_SESSION['mgrDocgroups'] = $groups;
            $this->assertFalse((new ResourceSeoAccess(Context::$core))->allows(99, 'document'));
        }
    }

    /**
     * Products inherit the catalog decision; articles retain their module boundary.
     *
     * @since 1.4.0
     */
    public function testOwningModulePoliciesAndExistence(): void
    {
        $allowed = new ResourceSeoAccess(Context::$core, static fn (): bool => true);
        $denied = new ResourceSeoAccess(Context::$core, static fn (): bool => false);
        $this->assertTrue($allowed->allows(42, 'product'));
        $this->assertFalse($denied->allows(42, 'product'));
        $this->assertFalse($allowed->allows(555, 'product'));
        $this->assertTrue($allowed->allows(42, 'article'));
        $this->assertFalse($allowed->allows(555, 'article'));
        $this->assertFalse($allowed->allows(42, 'unknown'));
        $noModule = new ResourceSeoAccess($this->core(true, 4, ['access_permissions']));
        $this->assertFalse($noModule->allows(42, 'product'));
        $this->assertFalse($noModule->allows(42, 'article'));
        $disabled = new ResourceSeoAccess($this->core(true, 4, null, false));
        $this->assertFalse($disabled->allows(42, 'product'));
        $this->assertFalse($disabled->allows(42, 'article'));
    }

    /**
     * The default adapter delegates when the owning commerce policy is installed.
     *
     * Its class fixture is process-local so the remaining suite still exercises
     * legacy installations without this optional dependency.
     *
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultAdapterHonorsInstalledCommercePolicy(): void
    {
        require dirname(__DIR__) . '/Fixtures/CommerceCatalogPolicy.php';
        $policy = new ResourceSeoAccess(Context::$core);
        $this->assertFalse($policy->allows(42, 'product'));
        \Seiger\sCommerce\Services\ManagerAccess::$allowed = true;
        $this->assertTrue($policy->allows(42, 'product'));
        $this->assertSame(['contentSave', 'contentSave'], \Seiger\sCommerce\Services\ManagerAccess::$actions);
    }

    /**
     * Reject direct POST identity/type substitution before the real memory writer.
     *
     * @param mixed $data Submitted sseo value.
     * @since 1.4.0
     */
    #[DataProvider('forbiddenPayloads')]
    public function testModuleSaveDeniesWithoutChangingSeo(mixed $data): void
    {
        $before = DB::table('s_seo')->get()->all();
        Context::$request = Request::create('/sseo/modulesave', 'POST', ['sseo' => $data]);
        try {
            (new sSeoController())->updateModuleFields();
            $this->fail('Forbidden resource reached the writer.');
        } catch (AccessDeniedHttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame([], $this->writer->writes);
        $this->assertEquals($before, DB::table('s_seo')->get()->all());
    }

    /**
     * Supply forbidden direct-save envelopes, including forged creation mode.
     *
     * @return array<string, array{mixed}> Hostile/missing direct manager targets.
     * @since 1.4.0
     */
    public static function forbiddenPayloads(): array
    {
        return ['other document' => [['resource_id' => 99, 'base' => ['meta_title' => 'changed']]],
            'missing resource' => [['resource_id' => 555]], 'unknown type' => [['resource_id' => 42, 'resource_type' => 'unknown']],
            'array identity' => [['resource_id' => [42]]], 'string envelope' => ['bad'],
            'fake creation' => [['resource_id' => 99, 'mode' => 'new', 'base' => ['meta_title' => 'changed']]]];
    }

    /**
     * An authorized POST updates only its selected target through the real writer.
     *
     * @since 1.4.0
     */
    public function testModuleSaveUsesAuthorizedResourceAndOverridesNestedIdentity(): void
    {
        Context::$request = Request::create('/sseo/modulesave', 'POST', ['sseo' => [
            'resource_id' => '42', 'base' => ['meta_title' => 'Own edit', 'resource_id' => 99, 'resource_type' => 'article'],
        ]]);
        $this->writer->stopAfterSave = true;
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['managerUrl'])->getMock();
        $controller->method('managerUrl')->willReturn('/manager/');
        try {
            $controller->updateModuleFields();
            $this->fail('The fixture did not stop navigation after saving.');
        } catch (Saved) {}
        $this->assertSame('Own edit', DB::table('s_seo')->where('resource_id', 42)->value('meta_title'));
        $this->assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
        $this->assertSame(2, DB::table('s_seo')->count());
    }

    /**
     * Real resource writes return normally with a safe 303 and preserve unrelated rows.
     *
     * @param string|null $referer Browser return candidate.
     * @param mixed $previous Session previous URL.
     * @param string $expected Final origin-relative Location.
     * @since 1.4.0
     */
    #[DataProvider('moduleReturns')]
    public function testModuleSaveReturnsThroughResponse(string|null $referer, mixed $previous, string $expected): void
    {
        Transport::$settings = ['seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']];
        Context::$request = Request::create('https://example.test/shop/sseo/modulesave', 'POST', ['sseo' => [
            'resource_id' => '42', 'base' => ['meta_title' => 'Saved with response'],
        ], 'return_url' => 'https://other.test/ignored']);
        if ($referer !== null) { Context::$request->headers->set('referer', $referer); }
        $store = new Store('module-return-fixture', new ArraySessionHandler(120));
        $store->put('_previous.url', $previous);
        Context::$request->setLaravelSession($store);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['managerUrl'])->getMock();
        $controller->method('managerUrl')->willReturn('https://configuration.test/shop/Backend/');
        $response = $controller->updateModuleFields();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame($expected, $response->getTargetUrl());
        self::assertSame($expected, $response->headers->get('Location'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('Saved with response', DB::table('s_seo')->where('resource_id', 42)->value('meta_title'));
        self::assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
        self::assertCount(1, $this->writer->writes);
    }

    /**
     * Include untrusted returns and literal entities after successful authorized saves.
     *
     * @return array<string, array{string|null, mixed, string}> POST return scenarios.
     * @since 1.4.0
     */
    public static function moduleReturns(): array
    {
        $root = '/shop/Backend/';
        return ['manager editor' => ['https://example.test/shop/Backend/index.php?a=27&id=42', null, $root . 'index.php?a=27&id=42'],
            'entities not decoded' => [$root . 'index.php?x=&amp;value=1&#13;literal', null, $root . 'index.php?x=&amp;value=1&#13;literal'],
            'session' => [null, $root . 'index.php?a=112&id=7', $root . 'index.php?a=112&id=7'],
            'external header wins and refuses' => ['https://other.test/shop/Backend/index.php', $root . 'session', $root],
            'public path' => ['https://example.test/public/page', null, $root],
            'missing' => [null, null, $root], 'malformed session' => [null, [], $root],
            'encoded separator' => [$root . '%2fother.test', null, $root]];
    }

    /**
     * Bad manager configuration must stop before the production SEO writer.
     *
     * @since 1.4.0
     */
    public function testModuleSaveRejectsBadManagerConfigurationBeforeWriting(): void
    {
        Context::$request = Request::create('/sseo/modulesave', 'POST', ['sseo' => [
            'resource_id' => 42, 'base' => ['meta_title' => 'Must not persist'],
        ]]);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['managerUrl'])->getMock();
        $controller->method('managerUrl')->willReturn('//other.test/manager/');
        try {
            $controller->updateModuleFields();
            self::fail('Bad manager configuration must not produce a redirect.');
        } catch (\InvalidArgumentException) {}
        self::assertSame([], $this->writer->writes);
        self::assertSame('Original 42', DB::table('s_seo')->where('resource_id', 42)->value('meta_title'));
    }

    /**
     * Server document events fix the target and cannot save another resource/type.
     *
     * @since 1.4.0
     */
    public function testDocumentEventPinsIdentityAndRetainsOtherRows(): void
    {
        Context::$request = Request::create('/', 'POST', ['sseo' => [
            'resource_id' => 99, 'resource_type' => 'article', 'base' => ['meta_title' => 'Event edit'],
        ]]);
        Event::dispatch('evolution.OnDocFormSave', [['id' => 42, 'mode' => 'upd']]);
        $this->assertSame(42, $this->writer->writes[0]['resource_id']);
        $this->assertSame('document', $this->writer->writes[0]['resource_type']);
        $this->assertSame('Event edit', DB::table('s_seo')->where('resource_id', 42)->value('meta_title'));
        $this->assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
    }

    /**
     * Product save events also fix identity and retain their default domain.
     *
     * @since 1.4.0
     */
    public function testProductEventPinsIdentityAndDomain(): void
    {
        Context::$request = Request::create('/', 'POST', ['sseo' => [
            'resource_id' => 99, 'resource_type' => 'document', 'base' => ['meta_title' => 'Product edit', 'domain_key' => 'default'],
        ]]);
        Event::dispatch('evolution.sCommerceAfterProductContentSave', [[
            'product' => (object)['id' => 42], 'content' => (object)['lang' => 'base'],
        ]]);
        $this->assertSame(42, $this->writer->writes[0]['resource_id']);
        $this->assertSame('product', $this->writer->writes[0]['resource_type']);
        $row = DB::table('s_seo')->where('resource_type', 'product')->first();
        $this->assertSame('Product edit', $row->meta_title);
        $this->assertSame('default', $row->domain_key);
        $this->assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
    }

    /** Event adapters preserve a selected registered site and retain other domain rows. @since 1.4.0 */
    #[DataProvider('siteEvents')]
    public function testModuleEventsPreserveRegisteredDomainSelection(string $type): void
    {
        $this->writer->registeredSites = ['default', 'beta'];
        DB::table('s_seo')->insert(['resource_id' => 42, 'resource_type' => $type, 'domain_key' => 'default', 'lang' => 'base', 'meta_title' => 'Keep default']);
        $seo = ['base' => ['meta_title' => 'Beta edit', 'domain_key' => 'beta']];
        Context::$request = Request::create('/', 'POST', ['sseo' => $seo]);
        if ($type === 'product') {
            Event::dispatch('evolution.sCommerceAfterProductContentSave', [['product' => (object)['id' => 42], 'content' => (object)['lang' => 'base']]]);
        } else {
            Event::dispatch('evolution.sArticlesAfterContentSave', [['article' => (object)['id' => 42, 'parent' => 7],
                'content' => (object)['lang' => 'base'], 'data' => ['seo' => $seo]]]);
        }
        self::assertSame('Beta edit', DB::table('s_seo')->where('resource_type', $type)->where('domain_key', 'beta')->value('meta_title'));
        self::assertSame('Keep default', DB::table('s_seo')->where('resource_type', $type)->where('domain_key', 'default')->value('meta_title'));
        self::assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
    }

    /** @return array<string,array{string}> Optional module event adapters. @since 1.4.0 */
    public static function siteEvents(): array { return ['product' => ['product'], 'article' => ['article']]; }

    /** Bad event groups/domains and manager values reject before any SEO row changes. @since 1.4.0 */
    #[DataProvider('invalidSaveInputs')]
    public function testMalformedSavePayloadsDoNotWrite(string $entry, array $seo): void
    {
        $before = DB::table('s_seo')->orderBy('seoid')->get()->all();
        Context::$request = Request::create('https://example.test/sseo/modulesave', 'POST', ['sseo' =>
            array_replace($seo, ['resource_id' => 42, 'resource_type' => 'document'])]);
        try {
            if ($entry === 'manager') {
                $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['managerUrl'])->getMock();
                $controller->method('managerUrl')->willReturn('https://example.test/manager/');
                $controller->updateModuleFields();
            } elseif ($entry === 'document') {
                Event::dispatch('evolution.OnDocFormSave', [['id' => 42, 'mode' => 'upd']]);
            } elseif ($entry === 'product') {
                Event::dispatch('evolution.sCommerceAfterProductContentSave', [['product' => (object)['id' => 42], 'content' => (object)['lang' => 'base']]]);
            } else {
                Event::dispatch('evolution.sArticlesAfterContentSave', [['article' => (object)['id' => 42],
                    'content' => (object)['lang' => 'base'], 'data' => ['seo' => $seo]]]);
            }
            self::fail('Expected rejected resource SEO submission');
        } catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
        self::assertEquals($before, DB::table('s_seo')->orderBy('seoid')->get()->all());
    }

    /** @return iterable<string,array{string,array}> All manager/event paths share strict payload checks. @since 1.4.0 */
    public static function invalidSaveInputs(): iterable
    {
        foreach (['manager', 'document', 'product', 'article'] as $entry) {
            yield "$entry malformed group" => [$entry, ['base' => 'not an array']];
            yield "$entry unknown site" => [$entry, ['base' => ['meta_title' => 'Must not save', 'domain_key' => 'unknown']]];
        }
        yield 'article later unknown locale' => ['article', ['base' => ['meta_title' => 'Must not save'], 'zz' => ['meta_title' => 'x']]];
    }

    /**
     * New-document permission is accepted only from the server save event mode.
     *
     * @since 1.4.0
     */
    public function testNewDocumentPermissionDoesNotAuthorizeEditing(): void
    {
        Context::$core = $this->core(true, 4, ['access_permissions', 'new_document', 'save_document']);
        Context::$request = Request::create('/', 'POST', ['sseo' => ['base' => ['meta_title' => 'New document']]]);
        Event::dispatch('evolution.OnDocFormSave', [['id' => 7, 'mode' => 'new']]);
        $this->assertSame('New document', DB::table('s_seo')->where('resource_id', 7)->value('meta_title'));
        $this->assertFalse((new ResourceSeoAccess(Context::$core))->allows(7, 'document'));
        Context::$request = Request::create('/sseo/modulesave', 'POST', ['sseo' => [
            'resource_id' => 7, 'mode' => 'new', 'base' => ['meta_title' => 'Forged creation'],
        ]]);
        try {
            (new sSeoController())->updateModuleFields();
            $this->fail('Direct POST enabled trusted-event creation mode.');
        } catch (AccessDeniedHttpException) {}
        $this->assertCount(1, $this->writer->writes);
        $this->assertSame('New document', DB::table('s_seo')->where('resource_id', 7)->value('meta_title'));
    }

    /**
     * Article events keep their server identity and the existing data.seo contract.
     *
     * @since 1.4.0
     */
    public function testArticleEventUsesServerIdentityAndModalData(): void
    {
        Context::$request = Request::create('/', 'POST', ['sseo' => [
            'resource_id' => 99, 'resource_type' => 'document', 'base' => ['meta_title' => 'Request override'],
        ]]);
        Event::dispatch('evolution.sArticlesAfterContentSave', [[
            'article' => (object)['id' => 42, 'parent' => 7], 'content' => (object)['lang' => 'base'],
            'data' => ['seo' => ['base' => ['meta_title' => 'Article modal']]],
        ]]);
        $row = DB::table('s_seo')->where('resource_type', 'article')->first();
        $this->assertSame(42, $row->resource_id);
        $this->assertSame('Article modal', $row->meta_title);
        $this->assertSame('default', $row->domain_key);
        $this->assertSame('Original 99', DB::table('s_seo')->where('resource_id', 99)->value('meta_title'));
    }

    /**
     * Existing module resources cannot bypass missing edit rights through POST/events.
     *
     * @since 1.4.0
     */
    public function testDeniedModuleEventsAndPostsDoNotWriteExistingResources(): void
    {
        Context::$core = $this->core(true, 4, ['access_permissions']);
        $before = DB::table('s_seo')->get()->all();
        foreach (['document', 'product', 'article'] as $type) {
            Context::$request = Request::create('/', 'POST', ['sseo' => [
                'resource_id' => 42, 'resource_type' => $type, 'base' => ['meta_title' => 'Forbidden'],
            ]]);
            try {
                (new sSeoController())->updateModuleFields();
                $this->fail('Missing owning-resource edit permission was ignored.');
            } catch (AccessDeniedHttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        Event::dispatch('evolution.OnDocFormSave', [['id' => 42, 'mode' => 'upd']]);
        Event::dispatch('evolution.sCommerceAfterProductContentSave', [['product' => (object)['id' => 42]]]);
        Event::dispatch('evolution.sArticlesAfterContentSave', [['article' => (object)['id' => 42]]]);
        $this->assertSame([], $this->writer->writes);
        $this->assertEquals($before, DB::table('s_seo')->get()->all());
    }

    /**
     * Denied/missing save targets and malformed envelopes never reach the writer.
     *
     * @since 1.4.0
     */
    public function testRejectedEventsDoNotWrite(): void
    {
        $before = DB::table('s_seo')->get()->all();
        foreach ([[], 'bad', ['base' => ['meta_title' => 'changed']]] as $input) {
            Context::$request = Request::create('/', 'POST', ['sseo' => $input]);
            Event::dispatch('evolution.OnDocFormSave', [['id' => 99, 'mode' => 'upd']]);
            Event::dispatch('evolution.sCommerceAfterProductContentSave', [['product' => (object)['id' => 555]]]);
            Event::dispatch('evolution.sArticlesAfterContentSave', [['article' => (object)['id' => 555]]]);
        }
        $this->assertSame([], $this->writer->writes);
        $this->assertEquals($before, DB::table('s_seo')->get()->all());
    }

    /**
     * Real read listeners deny before SEO queries, placeholders, and view rendering.
     *
     * @since 1.4.0
     */
    public function testReadListenersDoNotExposeForbiddenSeo(): void
    {
        $connection = $this->database->getConnection();
        $connection->enableQueryLog();
        $this->assertSame([null], Event::dispatch('evolution.OnRenderSeoFields', [['id' => 99]]));
        $this->assertSame([null], Event::dispatch('evolution.OnDocFormRender', [['id' => 99]]));
        Context::$core = $this->core(true, 4, ['access_permissions']);
        $this->assertSame([['seo' => []]], Event::dispatch('evolution.sArticlesManagerModalDataEvent', [['articleId' => 42]]));
        $this->assertSame([[]], Event::dispatch('evolution.sArticlesManagerModalFieldsEvent', [['articleId' => 42]]));
        $this->assertSame([], Context::$rendered);
        foreach ($connection->getQueryLog() as $query) {
            $this->assertStringNotContainsString('s_seo', $query['query']);
        }
    }

    /**
     * Authorized document rendering still receives its own fields and identity.
     *
     * @since 1.4.0
     */
    public function testAuthorizedReadRendersTheSelectedDocument(): void
    {
        $this->assertSame(['<p>authorized SEO</p>'], Event::dispatch('evolution.OnDocFormRender', [['id' => 42]]));
        $this->assertSame('Original 42', Context::$rendered['meta_title']);
        $this->assertSame(42, Context::$rendered['resource_id']);
        $this->assertSame('document', Context::$rendered['resource_type']);
    }

    /** Standalone document previews must use the owning site and restore the manager site afterwards. @since 2.0.0 */
    public function testStandaloneDocumentPreviewUsesItsOwnSite(): void
    {
        $writer = $this->createPartialMock(\Seiger\sSeo\sSeo::class, ['resourceSeoFallbackDomain']);
        $writer->method('resourceSeoFallbackDomain')->willReturn('alpha');
        sSeo::swap($writer);
        Context::$core = $this->core(settings: ['site_key' => 'beta']);
        $sites = [];
        Context::$core->method('setConfig')->willReturnCallback(static function ($key, $value) use (&$sites) {
            if ($key === 'site_key') {
                $sites[] = $value;
            }
        });
        Event::dispatch('evolution.OnDocFormRender', [['id' => 42]]);
        self::assertSame(['alpha', 'beta'], $sites);
        self::assertSame('alpha', Context::$rendered['domain_key']);
        self::assertSame('Original 42', Context::$rendered['meta_title']);
    }

    /** The product editor must select its own row even when a document shares the ID. @since 2.0.0 */
    public function testProductFieldsUseTheSelectedStorefrontAndLanguage(): void
    {
        $writer = $this->createPartialMock(\Seiger\sSeo\sSeo::class, ['resourceSeoLanguages', 'resourceSeoDomains']);
        $writer->method('resourceSeoLanguages')->willReturn([['uk', 'en'], 'uk']);
        $writer->method('resourceSeoDomains')->willReturn(['default', 'alpha', 'beta']);
        sSeo::swap($writer);
        Context::$core = $this->core(settings: ['check_sLang' => true, 'site_key' => 'beta']);
        foreach (['default', 'alpha', 'beta'] as $site) {
            DB::table('s_seo')->insert(['resource_id' => 42, 'resource_type' => 'product', 'domain_key' => $site,
                'lang' => 'en', 'meta_title' => 'Product ' . $site]);
        }
        Event::dispatch('evolution.OnRenderSeoFields', [['id' => 42, 'type' => 'product', 'lang' => 'en']]);
        self::assertSame('Product beta', Context::$rendered['meta_title']);
        self::assertSame('beta', Context::$rendered['domain_key']);
        self::assertSame('en', Context::$rendered['lang']);
        self::assertSame('product', Context::$rendered['resource_type']);
    }

    /** Round-trip scalar state through the standalone article tab without leaking the storage identity. @since 2.0.0 */
    public function testArticleModalCreateAndEditWithoutSLang(): void
    {
        $event = static fn (string $suffix, array $args = []) =>
            Event::dispatch("evolution.sArticlesManagerModal{$suffix}Event", [$args])[0];
        self::assertSame('seo', $event('Tabs')['name']);
        $defaults = $event('Defaults')['seo'];
        self::assertCount(8, $defaults);
        self::assertFalse($defaults['exclude_from_sitemap']);
        self::assertSame('0.5', $defaults['priority']);
        self::assertSame('weekly', $defaults['changefreq']);
        $fields = $event('Fields', ['articleId' => 42, 'data' => ['pagetitle' => 'Title', 'longtitle' => 'Long']]);
        self::assertSame(array_map(static fn ($name) => 'seo.' . $name, array_keys($defaults)), array_column($fields, 'name'));
        self::assertSame(['seo'], array_unique(array_column($fields, 'tab')));
        self::assertSame('Title, Long', $fields[3]['placeholder']);
        self::assertSame('articleModalOptions', $fields[0]['options_provider']);
        self::assertSame('checkbox', $fields[5]['type']);
        self::assertContains('max:255', $fields[4]['rules']);
        $state = array_replace($defaults, ['meta_title' => 'Edited', 'priority' => '0.0', 'exclude_from_sitemap' => true]);
        Event::dispatch('evolution.sArticlesAfterContentSave', [[
            'article' => (object)['id' => 42], 'content' => (object)['lang' => 'uk'], 'data' => ['seo' => $state],
        ]]);
        self::assertSame($state, $event('Data', ['articleId' => 42])['seo']);
        self::assertSame('base', DB::table('s_seo')->where('resource_type', 'article')->value('lang'));
        self::assertSame([], $event('Options', ['field' => ['name' => 'other.robots']]));
        foreach (['robots', 'priority', 'changefreq'] as $name) {
            $options = $event('Options', ['field' => ['name' => "seo.$name"]]);
            self::assertContains($state[$name], array_column($options, 'value'));
        }
    }

    /** Exercise translated Evo UI sections and the full payload repeated by each article translation save. @since 2.0.0 */
    public function testTranslatedArticleSectionsKeepManagerStateSeparateByLocale(): void
    {
        $writer = $this->createPartialMock(\Seiger\sSeo\sSeo::class, ['resourceSeoLanguages', 'resourceSeoDomains', 'resourceSeoFallbackDomain']);
        $writer->method('resourceSeoLanguages')->willReturn([['uk', 'en'], 'uk']);
        $writer->method('resourceSeoDomains')->willReturn(['default', 'alpha', 'beta']);
        $writer->method('resourceSeoFallbackDomain')->willReturn('alpha');
        sSeo::swap($writer);
        Context::$core = $this->core(settings: ['check_sLang' => true, 'site_key' => 'beta', 'site_name' => 'Demo',
            'sseo_meta_title_article_uk' => '[*pagetitle*] / [(site_name)] / [+lang+]']);
        $args = ['languages' => ['uk', 'en'], 'multilingual' => true];
        self::assertSame([null], Event::dispatch('evolution.sArticlesManagerModalTabsEvent', [$args]));
        $defaults = Event::dispatch('evolution.sArticlesManagerModalDefaultsEvent', [$args])[0]['seo'];
        self::assertSame(['uk', 'en'], array_keys($defaults));
        $fields = Event::dispatch('evolution.sArticlesManagerModalFieldsEvent', [$args + [
            'language' => 'uk', 'tab' => 'main_uk', 'section' => 'relations', 'prefix' => 'seo.uk.',
            'data' => ['translations' => ['uk' => ['pagetitle' => '[[Example]]'], 'en' => ['pagetitle' => 'Other']]],
        ]])[0];
        self::assertSame('seo.uk.meta_title', $fields[1]['name']);
        self::assertSame('[[Example]] / Demo / uk', $fields[1]['placeholder']);
        self::assertSame('main_uk', $fields[1]['tab']);
        self::assertSame('relations', $fields[1]['section']);
        $component = $this->createPartialMock(\EvoUI\Livewire\ModuleTable::class, ['modalFields']);
        $component->method('modalFields')->willReturn($fields);
        $rules = (new \ReflectionMethod($component, 'modalRules'))->invoke($component);
        self::assertSame(['nullable', 'string', 'max:255'], $rules['modalData.seo.uk.meta_title']);
        self::assertSame(['boolean'], $rules['modalData.seo.uk.exclude_from_sitemap']);
        self::assertCount(8, $rules);
        self::assertNotEmpty(Event::dispatch('evolution.sArticlesManagerModalOptionsEvent', [['field' => $fields[0]]])[0]);
        $defaults['uk']['meta_title'] = 'Українська';
        $defaults['en']['meta_title'] = 'English';
        foreach (['uk', 'en'] as $lang) {
            Event::dispatch('evolution.sArticlesAfterContentSave', [[
                'article' => (object)['id' => 42], 'content' => (object)['lang' => $lang], 'data' => ['seo' => $defaults],
            ]]);
        }
        self::assertSame(2, DB::table('s_seo')->where('resource_type', 'article')->where('domain_key', 'alpha')->count());
        $state = Event::dispatch('evolution.sArticlesManagerModalDataEvent', [$args + ['articleId' => 42]])[0]['seo'];
        self::assertSame($defaults, $state);
    }

    /** Match the sLang form listener and preserve other tabs' CMS context. @since 2.0.0 */
    public function testTranslatedResourceFormRestoresContextAndPublishesTheSelectedIdentity(): void
    {
        $writer = $this->createPartialMock(\Seiger\sSeo\sSeo::class, ['resourceSeoLanguages', 'resourceSeoDomains']);
        $writer->method('resourceSeoLanguages')->willReturn([['uk', 'en'], 'uk']);
        $writer->method('resourceSeoDomains')->willReturn(['default', 'alpha', 'beta']);
        sSeo::swap($writer);
        Context::$core = $this->core(settings: ['check_sLang' => true, 'site_key' => 'beta', 'lang' => 'en']);
        $changes = [];
        Context::$core->method('setConfig')->willReturnCallback(static function ($key, $value) use (&$changes) {
            $changes[] = [$key, $value];
        });
        self::assertSame([null], Event::dispatch('evolution.OnDocFormRender', [['id' => 42]]));
        $params = ['id' => 42, 'lang' => 'uk', 'domain_key' => 'alpha'];
        Event::dispatch('evolution.OnRenderSeoFields', [$params]);
        self::assertSame([['lang', 'uk'], ['site_key', 'alpha'], ['lang', 'en'], ['site_key', 'beta']], $changes);
        $seen = [];
        Event::listen('sSeo.FieldsRender', static function (array $context) use (&$seen) {
            $seen = $context;
            return '<p>Extension</p>';
        });
        Event::listen('sSeo.FieldsRender', static fn () => throw new \RuntimeException('broken listener'));
        Event::listen('sSeo.FieldsRender', static fn () => '<p>Next</p>');
        $blade = file_get_contents(dirname(__DIR__, 2) . '/views/partials/fieldsBlock.blade.php');
        $start = strpos($blade, '@php($sseoExtensions');
        $slot = substr($blade, $start, strpos($blade, '@endif', $start) + 6 - $start);
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());
        $html = (static function (string $compiled, array $fields): string {
            extract($fields, EXTR_SKIP);
            $fieldLang = $fields['lang'];
            ob_start();
            try { eval('?>' . $compiled); return ob_get_contents(); }
            finally { ob_end_clean(); }
        })($compiler->compileString($slot), Context::$rendered);
        self::assertStringContainsString("<p>Extension</p>\n<p>Next</p>", $html);
        self::assertStringContainsString('data-sseo-lang="uk"', $html);
        self::assertSame('alpha', $seen['domain_key']);
        self::assertSame('uk', $seen['lang']);
        self::assertSame('Original 42', $seen['fields']['meta_title']);
        self::assertSame([null], Event::dispatch('evolution.OnRenderSeoFields', [array_replace($params, ['lang' => 'xx'])]));
        self::assertSame([null], Event::dispatch('evolution.OnRenderSeoFields', [array_replace($params, ['domain_key' => 'disabled'])]));
    }

    /**
     * The legacy product handler must reject before calling its external controller.
     *
     * @since 1.4.0
     */
    public function testLegacyProductReadDeniesBeforeExternalController(): void
    {
        Context::$core = $this->core(true, 4, ['access_permissions']);
        Context::$request = Request::create('/', 'GET', ['get' => 'sseoproduct', 'i' => 42]);
        $this->expectException(AccessDeniedHttpException::class);
        eval('namespace Seiger\sSeo\Tests\Fixtures\ResourceSeo; ' . substr(
            file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/modulesSeoTabHandler.php'), 5
        ));
    }

    /**
     * Supply effective mgr permissions and optional module availability only.
     *
     * @param bool $loggedIn Manager authentication result.
     * @param mixed $identity Manager ID, including malformed regression cases.
     * @param array|null $permissions Effective permission keys; null uses fixture defaults.
     * @param bool $modules Whether optional content packages are enabled.
     * @param array $settings Overrides for site, language and article templates.
     * @return Core Constructor-free CMS double.
     * @since 1.4.0
     */
    private function core(bool $loggedIn = true, mixed $identity = 4, ?array $permissions = null, bool $modules = true, array $settings = []): Core
    {
        $permissions ??= ['access_permissions', 'edit_document', 'save_document', 'exec_module'];
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn($loggedIn);
        $core->method('getLoginUserID')->with('mgr')->willReturn($identity);
        $core->method('hasPermission')->willReturnCallback(function (string $permission, string $context) use ($permissions): int {
            $this->assertSame('mgr', $context);
            return (int)in_array($permission, $permissions, true);
        });
        $core->method('getConfig')->willReturnCallback(static fn (string $key, mixed $default = null): mixed =>
            in_array($key, ['check_sCommerce', 'check_sArticles'], true) ? $modules : ($settings[$key] ?? $default)
        );
        return $core;
    }
}
