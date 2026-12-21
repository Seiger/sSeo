<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Tests\Fixtures\RedirectTransport\Context as Transport;
use Seiger\sSeo\Tests\Fixtures\RedirectTransport\Cookies;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';
require_once dirname(__DIR__) . '/Fixtures/RedirectContext.php';

/**
 * Exercise real list/insert/delete SQL after the production redirect guards.
 *
 * A prefixed SQLite memory table holds rows for multiple sites. Only credentials,
 * cookie reads and final view transport are doubled; no CMS or HTTP server runs.
 *
 * @since 1.4.0
 */
class RedirectControllerAccessTest extends TestCase
{
    private Manager $database;
    private array $previous;
    private array $paginator;

    /**
     * Provide disposable rows and isolate every facade/context/paginator setting used.
     *
     * The existing SQLite natural-sort scope expects regexp_replace/regexp_instr.
     * Register PCRE equivalents on this memory connection only to execute the real
     * emitted SQL; this does not install SQL functions in an application database.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [DB::getFacadeRoot(), Schema::getFacadeRoot(), Cookie::getFacadeRoot(),
            Model::getConnectionResolver(), Context::$core, Context::$request, Transport::$row, Facade::getFacadeApplication()];
        $reflection = new ReflectionClass(Paginator::class);
        foreach (['defaultView', 'currentPageResolver', 'currentPathResolver'] as $property) {
            $this->paginator[$property] = $reflection->getStaticPropertyValue($property);
        }
        Paginator::defaultView('fixture.initial');
        Paginator::currentPageResolver(static fn(): int => 1);
        Paginator::currentPathResolver(static fn(): string => '/sseo/redirects');
        $container = new Container();
        $container->instance('request', Request::create('/sseo/redirects', 'GET', [], ['sSeoPerPage' => '2']));
        Facade::setFacadeApplication($container);
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'redirect_test_']);
        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $this->database->getConnection()->setPdo($pdo);
        $pdo->createFunction('regexp_replace', static fn(string $value, string $pattern, string $replacement): string =>
            preg_replace('/' . $pattern . '/u', $replacement, $value), 3);
        $pdo->createFunction('regexp_instr', static function (string $value, string $pattern): int {
            return preg_match('/' . $pattern . '/u', $value, $match, PREG_OFFSET_CAPTURE)
                ? mb_strlen(substr($value, 0, $match[0][1])) + 1 : 0;
        }, 2);
        Model::setConnectionResolver($this->database->getDatabaseManager());
        DB::swap($this->database->getDatabaseManager());
        Schema::swap($this->database->getConnection()->getSchemaBuilder());
        Cookie::swap(new Cookies());
        Transport::$row = null;
        Schema::create('s_redirects', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('site_key'); $table->string('old_url'); $table->string('new_url');
            $table->integer('type'); $table->timestamps();
        });
        DB::table('s_redirects')->insert([
            ['id' => 1, 'site_key' => 'all', 'old_url' => 'alpha', 'new_url' => '/first', 'type' => 301],
            ['id' => 2, 'site_key' => 'site-a', 'old_url' => 'beta', 'new_url' => '/second', 'type' => 302],
            ['id' => 3, 'site_key' => 'site-b', 'old_url' => 'gamma', 'new_url' => '/third', 'type' => 307],
        ]);
    }

    /**
     * Disconnect the memory DB and restore static state even after denial/failure.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $this->database->getConnection()->disconnect();
        [$db, $schema, $cookie, $resolver, $core, $request, $row, $app] = $this->previous;
        DB::swap($db); Schema::swap($schema); Cookie::swap($cookie);
        Facade::setFacadeApplication($app);
        if ($resolver === null) { Model::unsetConnectionResolver(); } else { Model::setConnectionResolver($resolver); }
        Context::$core = $core; Context::$request = $request; Transport::$row = $row;
        $reflection = new ReflectionClass(Paginator::class);
        foreach ($this->paginator as $property => $value) { $reflection->setStaticPropertyValue($property, $value); }
    }

    /**
     * Refuse all three direct endpoints before SQL, paginator mutation or cache clearing.
     *
     * @param bool $loggedIn Manager authentication result.
     * @param mixed $id Session identity.
     * @param list<string> $permissions Explicit manager rights.
     * @since 1.4.0
     */
    #[DataProvider('deniedContexts')]
    public function testDirectCallsDenyBeforeAnyQuery(bool $loggedIn, mixed $id, array $permissions): void
    {
        Context::$core = $this->core($loggedIn, $id, $permissions);
        Context::$core->expects(self::never())->method('getConfig');
        Context::$core->expects(self::never())->method('clearCache');
        $before = DB::table('s_redirects')->orderBy('id')->get()->all();
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['view'])->getMock();
        $controller->expects(self::never())->method('view');
        $connection = $this->database->getConnection();
        $connection->enableQueryLog();
        foreach (['redirects' => 'GET', 'addRedirect' => 'POST', 'delRedirect' => 'DELETE'] as $action => $method) {
            Context::$request = $method === 'DELETE' ? Request::create('/sseo/dredirect', 'DELETE', [], [], [],
                ['CONTENT_TYPE' => 'application/json'], '{"id":3}') : Request::create('/sseo/redirects', $method, [
                    'old_url' => 'new', 'new_url' => '/target', 'redirect_type' => 301, 'site_key' => 'site-b',
                ]);
            $connection->flushQueryLog();
            try {
                $controller->{$action}();
                self::fail('A direct redirect endpoint bypassed authorization: ' . $action);
            } catch (AccessDeniedHttpException $exception) {
                self::assertSame(403, $exception->getStatusCode());
            }
            self::assertSame([], $connection->getQueryLog());
            self::assertSame('fixture.initial', Paginator::$defaultView);
        }
        self::assertNull(Transport::$row);
        self::assertEquals($before, DB::table('s_redirects')->orderBy('id')->get()->all());
    }

    /**
     * Treat other package/CMS rights and a numeric administrator ID as insufficient.
     *
     * @return array<string, array{bool, mixed, list<string>}>
     * @since 1.4.0
     */
    public static function deniedContexts(): array
    {
        return [
            'anonymous' => [false, 42, ['access_permissions', 'sseo.manage_redirects']],
            'CLI no ID' => [true, false, ['access_permissions', 'sseo.manage_redirects']],
            'overflow ID' => [true, str_repeat('9', 40), ['access_permissions', 'sseo.manage_redirects']],
            'manager only' => [true, 42, ['access_permissions']],
            'no mgr access' => [true, 42, ['sseo.manage_redirects']],
            'CMS settings only' => [true, 42, ['access_permissions', 'settings']],
            'sSeo settings only' => [true, 42, ['access_permissions', 'sseo.manage_settings']],
            'files only' => [true, 42, ['access_permissions', 'sseo.manage_files']],
            'templates only' => [true, 42, ['access_permissions', 'sseo.manage_templates']],
            'resource rights' => [true, 42, ['access_permissions', 'edit_document', 'save_document']],
            'admin no grant' => [true, 1, ['access_permissions', 'settings']],
        ];
    }

    /**
     * Preserve real pagination/search and all-site visibility for an authorized manager.
     *
     * @since 1.4.0
     */
    public function testAuthorizedListRetainsPaginationAndSearch(): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->method('getConfig')->with('check_sMultisite', false)->willReturn(false);
        Context::$core->expects(self::never())->method('clearCache');
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['view'])->getMock();
        $controller->method('view')->willReturnCallback(static fn(string $view, array $data): array => [$view, $data]);
        Context::$request = Request::create('/sseo/redirects', 'GET');
        [$view, $data] = $controller->redirects();
        self::assertSame('redirectsTab', $view);
        self::assertSame(3, $data['redirects']->total());
        self::assertCount(2, $data['redirects']->items());
        self::assertSame(['alpha', 'beta'], $data['redirects']->getCollection()->pluck('old_url')->all());
        Context::$request = Request::create('/sseo/redirects?s=site-b', 'GET');
        [, $data] = $controller->redirects();
        self::assertSame(1, $data['redirects']->total());
        self::assertSame('site-b', $data['redirects']->items()[0]->site_key);
    }

    /**
     * Persist a real row and clear cache only after insert for an authorized manager.
     *
     * External HTTP(S) targets remain valid under the shared stored-target policy.
     *
     * @since 1.4.0
     */
    public function testAuthorizedInsertRetainsStoredFieldsAndResponse(): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->expects(self::once())->method('clearCache')->with('full')->willReturnCallback(static function (): void {
            self::assertSame(4, DB::table('s_redirects')->count());
        });
        Context::$request = Request::create('/sseo/aredirect', 'POST', [
            'old_url' => ' /new ', 'new_url' => ' https://external.test/landing ', 'redirect_type' => 301, 'site_key' => 'site-b',
        ]);
        $result = (new sSeoController())->addRedirect();
        self::assertTrue($result['success']);
        self::assertSame('sSeo::global.success_updated', $result['message']);
        self::assertSame('<tr>redirect fixture</tr>', $result['html']);
        $record = DB::table('s_redirects')->where('old_url', 'new')->first();
        self::assertNotNull($record);
        self::assertSame('site-b', $record->site_key);
        self::assertSame('https://external.test/landing', $record->new_url);
        self::assertSame(301, $record->type);
        self::assertSame('sSeo::partials.redirects.tableRow', Transport::$row[0]);
        self::assertSame($record->id, Transport::$row[1]['item']->getKey());
    }

    /**
     * Bad target values return a fixed error before SQL, rendering or cache effects.
     *
     * @param mixed $target Raw form value, including non-string input.
     * @since 1.4.0
     */
    #[DataProvider('invalidTargets')]
    public function testInvalidTargetDoesNotQueryOrWrite(mixed $target): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->expects(self::never())->method('clearCache');
        Context::$request = Request::create('/sseo/aredirect', 'POST', [
            'old_url' => 'alpha', 'new_url' => $target, 'redirect_type' => 301, 'site_key' => 'site-b',
        ]);
        $before = DB::table('s_redirects')->orderBy('id')->get()->toJson();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = (new sSeoController())->addRedirect();
        self::assertSame(['success' => false, 'message' => 'sSeo::global.invalid_redirect_target'], $result);
        self::assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        self::assertSame($before, DB::table('s_redirects')->orderBy('id')->get()->toJson());
        self::assertNull(Transport::$row);
    }

    /**
     * Check the request-to-writer boundary independently of the pure parser suite.
     *
     * @return array<string, array{mixed}> Rejected form values.
     * @since 1.4.0
     */
    public static function invalidTargets(): array
    {
        return ['missing' => [null], 'array' => [['/target']], 'number' => [42], 'boolean' => [true],
            'empty' => [' '], 'scheme' => ['javascript:marker'], 'protocol relative' => ['//partner.test/'],
            'credentials' => ['https://user@partner.test/'], 'raw newline' => ["/Target\r\nX: marker"],
            'encoded newline' => ['/Target?x=%0d%0a'], 'backslash' => ['/\\partner.test/'],
            'bad percent' => ['/bad%'], 'bad port' => ['https://partner.test:65536/']];
    }

    /**
     * Accepted destinations preserve their opaque components and selected rule status.
     *
     * @param string $target Form reference.
     * @param int|string $status Supported integer or HTML form spelling.
     * @param string $expected Exact stored destination.
     * @since 1.4.0
     */
    #[DataProvider('validTargets')]
    public function testValidatedInsert(string $target, int|string $status, string $expected): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->expects(self::once())->method('clearCache')->with('full');
        Context::$request = Request::create('/sseo/aredirect', 'POST', [
            'old_url' => '0', 'new_url' => $target, 'redirect_type' => $status,
        ]);
        self::assertTrue((new sSeoController())->addRedirect()['success']);
        $record = DB::table('s_redirects')->where('old_url', '0')->first();
        self::assertSame($expected, $record->new_url);
        self::assertSame((int)$status, $record->type);
        self::assertSame('all', $record->site_key);
    }

    /**
     * Retain root/path-relative, zero, query/fragment and intended cross-origin rules.
     *
     * @return array<array{string, int|string, string}> Accepted request cases.
     * @since 1.4.0
     */
    public static function validTargets(): array
    {
        return [['/New?x=Ab%2f+Y&x=2#Section', 301, '/New?x=Ab%2f+Y&x=2#Section'],
            ['../New', '302', '../New'], ['0', '307', '0'], ['?Page=2', 302, '?Page=2'],
            [' https://Partner.TEST/Offer?x=1&x=2#Part ', '301', 'https://Partner.TEST/Offer?x=1&x=2#Part'],
            ['http://partner.test:8080/Offer', 307, 'http://partner.test:8080/Offer']];
    }

    /**
     * Malformed companion fields must not trigger type warnings or database writes.
     *
     * @param array $override Invalid field/type override.
     * @since 1.4.0
     */
    #[DataProvider('invalidFields')]
    public function testMalformedRedirectFields(array $override): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->expects(self::never())->method('clearCache');
        Context::$request = Request::create('/sseo/aredirect', 'POST', array_replace([
            'old_url' => 'new', 'new_url' => '/Target', 'redirect_type' => 302, 'site_key' => 'all',
        ], $override));
        DB::flushQueryLog(); DB::enableQueryLog();
        self::assertFalse((new sSeoController())->addRedirect()['success']);
        self::assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        self::assertSame(3, DB::table('s_redirects')->count());
    }

    /**
     * Do not coerce arrays, booleans, floats or partial status strings into rules.
     *
     * @return array<array{array}> Malformed form payloads.
     * @since 1.4.0
     */
    public static function invalidFields(): array
    {
        return [[['old_url' => []]], [['old_url' => 42]], [['old_url' => ' / ']],
            [['site_key' => []]], [['site_key' => '']], [['redirect_type' => []]],
            [['redirect_type' => true]], [['redirect_type' => 301.5]], [['redirect_type' => '301suffix']],
            [['redirect_type' => 303]]];
    }

    /**
     * Delete only the selected row through the actual global-capability endpoint.
     *
     * The existing delete path does not clear cache; this task retains that behavior.
     *
     * @since 1.4.0
     */
    public function testAuthorizedDeletePreservesOtherSitesRows(): void
    {
        Context::$core = $this->core(true, 42, ['access_permissions', 'sseo.manage_redirects']);
        Context::$core->expects(self::never())->method('clearCache');
        Context::$request = Request::create('/sseo/dredirect', 'DELETE', [], [], [],
            ['CONTENT_TYPE' => 'application/json'], '{"id":3}');
        $result = (new sSeoController())->delRedirect();
        self::assertSame(['success' => true, 'message' => 'sSeo::global.redirect_deleted'], $result);
        self::assertSame([1, 2], DB::table('s_redirects')->orderBy('id')->pluck('id')->all());
        self::assertNull(Transport::$row);
    }

    /**
     * Supply manager credentials without bootstrapping Core or a real session backend.
     *
     * @param bool $loggedIn mgr authentication result.
     * @param mixed $id Session manager identity.
     * @param list<string> $permissions Explicit manager rights.
     * @return Core Constructor-free identity/permission double.
     * @since 1.4.0
     */
    private function core(bool $loggedIn, mixed $id, array $permissions): Core
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn($loggedIn);
        $core->method('getLoginUserID')->with('mgr')->willReturn($id);
        $core->method('hasPermission')->willReturnCallback(static function (string $key, string $context) use ($permissions): int {
            self::assertSame('mgr', $context);
            return (int)in_array($key, $permissions, true);
        });
        return $core;
    }
}
