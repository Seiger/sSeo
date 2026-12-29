<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Models\sSeoModel;
use Seiger\sSeo\Tests\Fixtures\ResourcePayload\Context;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoPersistenceContext.php';

/** Execute unchanged writer bodies with actual Eloquent/transactions and a prefixed memory DB. @since 1.4.0 */
class ResourceSeoPersistenceTest extends TestCase
{
    private Manager $database;
    private mixed $resolver;
    private mixed $dispatcher;
    private object $writer;
    private int $saving = 0;

    /** Bind inert optional models and create only disposable resource/SEO fixtures. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->resolver = Model::getConnectionResolver();
        $this->dispatcher = Model::getEventDispatcher();
        $container = new Container();
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'seo_payload_']);
        Model::setConnectionResolver($this->database->getDatabaseManager());
        Model::setEventDispatcher(new Dispatcher($container));
        Context::$languages = ['uk', 'en'];
        Context::$default = 'uk';
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => in_array($key, ['check_sLang', 'check_sMultisite'], true) ? true : $default);
        Context::$core = $core;
        $class = 'Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload\\sSeo';
        if (!class_exists($class, false)) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/src/sSeo.php');
            $source = str_replace(['namespace Seiger\\sSeo;', 'use Seiger\\sMultisite\\Models\\sMultisite;',
                'use Seiger\\sArticles\\Models\\sArticle;', 'use Seiger\\sLang\\Facades\\sLang;'],
                ['namespace Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload;',
                    'use Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload\\Sites as sMultisite;',
                    'use Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload\\Articles as sArticle;',
                    'use Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload\\Languages as sLang;'], $source);
            eval(substr($source, 5));
        }
        $this->writer = new $class();
        $schema = $this->database->getConnection()->getSchemaBuilder();
        $schema->create('s_multisite', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('key'); $table->integer('active');
            $table->integer('resource'); $table->integer('site_start');
        });
        $schema->create('site_content', static function (Blueprint $table): void {
            $table->integer('id')->primary(); $table->integer('parent'); $table->integer('deleted')->default(0);
        });
        $schema->create('s_articles', static function (Blueprint $table): void { $table->integer('id')->primary(); $table->integer('parent'); });
        $schema->create('s_seo', static function (Blueprint $table): void {
            $table->increments('seoid'); $table->integer('resource_id'); $table->string('resource_type');
            $table->string('domain_key')->default('default'); $table->string('lang')->default('base');
            foreach (['meta_title', 'meta_description', 'meta_keywords', 'canonical_url', 'og_title', 'og_description', 'og_image', 'og_type', 'twitter_card', 'robots', 'changefreq'] as $field) {
                $table->text($field)->default('');
            }
            $table->text('structured_data')->default(''); $table->text('extra_meta')->default('[]');
            $table->boolean('exclude_from_sitemap')->default(false); $table->decimal('priority', 2, 1)->default(0.5);
            $table->timestamp('last_modified')->nullable(); $table->string('custom_extension')->default('server-only'); $table->timestamps();
        });
        $db = $this->database->getConnection();
        $db->table('s_multisite')->insert([
            ['key' => 'alpha', 'active' => 1, 'resource' => 10, 'site_start' => 10],
            ['key' => 'beta', 'active' => 1, 'resource' => 20, 'site_start' => 20],
            ['key' => 'disabled', 'active' => 0, 'resource' => 30, 'site_start' => 30],
        ]);
        $db->table('site_content')->insert([['id' => 10, 'parent' => 0], ['id' => 20, 'parent' => 0], ['id' => 42, 'parent' => 10], ['id' => 99, 'parent' => 20]]);
        $db->table('s_articles')->insert(['id' => 7, 'parent' => 42]);
        foreach (['uk', 'en'] as $lang) {
            $db->table('s_seo')->insert(['resource_id' => 42, 'resource_type' => 'document', 'domain_key' => 'alpha', 'lang' => $lang,
                'meta_title' => 'Original ' . $lang, 'meta_description' => 'Keep description', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00']);
        }
        $db->table('s_seo')->insert(['resource_id' => 99, 'resource_type' => 'document', 'domain_key' => 'beta', 'lang' => 'uk', 'meta_title' => 'Other resource']);
        sSeoModel::saving(function (): void { $this->saving++; });
    }

    /** Restore Eloquent connection/event ownership and discard the memory database. @since 1.4.0 */
    protected function tearDown(): void
    {
        $this->database->getConnection()->disconnect();
        if ($this->resolver === null) { Model::unsetConnectionResolver(); } else { Model::setConnectionResolver($this->resolver); }
        if ($this->dispatcher === null) { Model::unsetEventDispatcher(); } else { Model::setEventDispatcher($this->dispatcher); }
        Context::$core = null;
    }

    /** Partial saves preserve other fields, schemas, languages, domains and resource IDs. @since 1.4.0 */
    public function testPartialUpdateUsesFixedAllowlistAndModelLifecycle(): void
    {
        $this->writer->updateSeoFields(['resource_id' => '42', 'base' => ['meta_title' => 'Changed', 'domain_key' => 'alpha',
            'resource_id' => 99, 'resource_type' => 'product', 'lang' => 'zz']]);
        $row = $this->rows()->where('resource_id', 42)->where('lang', 'uk')->first();
        self::assertSame('Changed', $row->meta_title);
        self::assertSame('Keep description', $row->meta_description);
        self::assertSame('server-only', $row->custom_extension);
        self::assertSame('2020-01-01 00:00:00', $row->created_at);
        self::assertSame('Original en', $this->rows()->where('resource_id', 42)->where('lang', 'en')->value('meta_title'));
        self::assertSame('Other resource', $this->rows()->where('resource_id', 99)->value('meta_title'));
        self::assertSame(1, $this->saving);
    }

    /** Every authorized resource type may select an active registered site explicitly. @since 1.4.0 */
    #[DataProvider('types')]
    public function testExplicitRegisteredSiteWinsOverFallback(string $type): void
    {
        $this->writer->updateSeoFields(['resource_id' => 42, 'resource_type' => $type, 'base' => ['meta_title' => 'Selected beta', 'domain_key' => 'beta']]);
        self::assertSame('Selected beta', $this->rows()->where('resource_type', $type)->where('resource_id', 42)->where('domain_key', 'beta')->value('meta_title'));
        self::assertSame('Original uk', $this->rows()->where('resource_type', 'document')->where('resource_id', 42)->where('domain_key', 'alpha')->where('lang', 'uk')->value('meta_title'));
    }

    /** @return array<string,array{string}> The supported owning resource types. @since 1.4.0 */
    public static function types(): array { return ['document' => ['document'], 'product' => ['product'], 'article' => ['article']]; }

    /** Missing sites retain server fallbacks for documents, products and article parents. @since 1.4.0 */
    public function testServerFallbacksAndBaseRowMigration(): void
    {
        $this->writer->updateSeoFields(['resource_id' => 42, 'base' => ['meta_title' => 'Tree alpha']]);
        self::assertSame('Tree alpha', $this->rows()->where('resource_id', 42)->where('lang', 'uk')->value('meta_title'));
        $this->writer->updateSeoFields(['resource_id' => 7, 'resource_type' => 'article', 'base' => ['meta_title' => 'Article tree']]);
        self::assertSame('alpha', $this->rows()->where('resource_type', 'article')->value('domain_key'));
        $this->rows()->insert(['resource_id' => 7, 'resource_type' => 'product', 'lang' => 'base', 'meta_title' => 'Legacy']);
        $id = $this->rows()->where('resource_type', 'product')->value('seoid');
        $this->writer->updateSeoFields(['resource_id' => 7, 'resource_type' => 'product', 'base' => ['meta_title' => 'Migrated']]);
        $row = $this->rows()->where('seoid', $id)->first();
        self::assertSame('uk', $row->lang);
        self::assertSame('default', $row->domain_key);
        self::assertSame('Migrated', $row->meta_title);
    }

    /** Resolve the editing site from the tree and keep fallback rows under their requested identities. @since 2.0.0 */
    public function testEditorSelectsTheOwningSiteAndNeverSubstitutesAnotherLanguage(): void
    {
        $db = $this->database->getConnection();
        $db->table('s_seo')->insert([
            ['resource_id' => 7, 'resource_type' => 'article', 'domain_key' => 'default', 'lang' => 'uk', 'meta_title' => 'Shared UK'],
            ['resource_id' => 7, 'resource_type' => 'article', 'domain_key' => 'alpha', 'lang' => 'base', 'meta_title' => 'Alpha base'],
            ['resource_id' => 7, 'resource_type' => 'article', 'domain_key' => 'default', 'lang' => 'en', 'meta_title' => 'Shared EN'],
            ['resource_id' => 7, 'resource_type' => 'article', 'domain_key' => 'beta', 'lang' => 'en', 'meta_title' => 'Beta EN'],
        ]);
        $db->enableQueryLog();
        $rows = $this->writer->resourceSeoFields(7, 'article', ['uk', 'en']);
        self::assertCount(1, array_filter($db->getQueryLog(), static fn ($q) => str_contains($q['query'], 's_seo')));
        self::assertSame('Alpha base', $rows['uk']['meta_title']);
        self::assertSame('Shared EN', $rows['en']['meta_title']);
        self::assertSame('alpha', $rows['en']['domain_key']);
        self::assertSame('uk', $rows['uk']['lang']);
        self::assertSame('beta', $this->writer->resourceSeoFields(99, 'document', ['uk'])['uk']['domain_key']);
        self::assertSame('Beta EN', $this->writer->resourceSeoFields(7, 'article', ['en'], 'beta')['en']['meta_title']);
        self::assertSame([], $this->writer->resourceSeoFields(7, 'article', ['uk'], 'disabled'));
        self::assertSame([], $this->writer->resourceSeoFields(7, 'article', ['de']));
        $new = $this->writer->resourceSeoFields(99, 'document', ['en'])['en'];
        self::assertSame(['resource_id' => 99, 'resource_type' => 'document', 'domain_key' => 'beta', 'lang' => 'en'], $new);
    }

    /** Changing site, type, language or resource within one request must invalidate the metadata cache. @since 2.0.0 */
    public function testFrontendAndEditorAgreeForProductsOnTwoSitesAndAfterSaving(): void
    {
        $settings = ['check_sLang' => true, 'check_sMultisite' => true, 'site_key' => 'beta', 'lang' => 'uk'];
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static function ($key, $default = null) use (&$settings) {
            return $settings[$key] ?? $default;
        });
        Context::$core = $core;
        $core->documentObject = ['type' => 'product', 'id' => 42];
        $db = $this->database->getConnection();
        foreach (['alpha' => 'Alpha', 'beta' => 'Beta', 'default' => 'Shared'] as $site => $title) {
            $db->table('s_seo')->insert(['resource_id' => 42, 'resource_type' => 'product', 'domain_key' => $site,
                'lang' => 'uk', 'meta_title' => $title, 'structured_data' => '{"x":1}']);
        }
        $db->table('s_seo')->insert(['resource_id' => 42, 'resource_type' => 'product', 'lang' => 'en', 'meta_title' => 'Shared EN']);
        self::assertSame('Beta', $this->writer->checkMetaTitle());
        $settings['site_key'] = 'alpha';
        self::assertSame('Alpha', $this->writer->checkMetaTitle());
        $settings['lang'] = 'en';
        self::assertSame('Shared EN', $this->writer->checkMetaTitle());
        $fields = $this->writer->resourceSeoFields(42, 'product', ['uk', 'en']);
        self::assertSame('alpha', $fields['en']['domain_key']);
        self::assertSame('Shared EN', $fields['en']['meta_title']);
        self::assertArrayNotHasKey('updated_at', $fields['uk']);
        self::assertSame(['x' => 1], $fields['uk']['structured_data']);
        $this->writer->updateSeoFields(['resource_id' => 42, 'resource_type' => 'product',
            'en' => ['meta_title' => 'Alpha EN', 'domain_key' => $fields['en']['domain_key']]]);
        self::assertSame('Alpha EN', $this->writer->checkMetaTitle());
        $settings['site_key'] = 'beta';
        self::assertSame('Shared EN', $this->writer->checkMetaTitle());
        $settings['lang'] = 'uk';
        $settings['site_key'] = 'alpha';
        $core->documentObject = ['type' => 'document', 'id' => 42];
        self::assertSame('Original uk', $this->writer->checkMetaTitle());
        $db->table('s_seo')->insert(['resource_id' => 10, 'resource_type' => 'document', 'lang' => 'uk', 'meta_title' => 'Root']);
        $core->documentObject['id'] = 10;
        self::assertSame('Root', $this->writer->checkMetaTitle());
    }

    /** One submitted article group can reach the listener more than once during a multilingual save. @since 2.0.0 */
    public function testRepeatedArticleTranslationEventsDoNotResaveCleanRows(): void
    {
        $data = ['resource_id' => 7, 'resource_type' => 'article', 'uk' => ['meta_title' => 'UK'], 'en' => ['meta_title' => 'EN']];
        $db = $this->database->getConnection();
        $db->enableQueryLog();
        $this->writer->updateSeoFields($data);
        self::assertCount(1, array_filter($db->getQueryLog(), static fn ($q) => str_contains($q['query'], 's_articles')));
        $this->writer->updateSeoFields($data);
        self::assertSame(2, $this->saving);
        $data['uk']['meta_title'] = 'Changed';
        $this->writer->updateSeoFields($data);
        self::assertSame(3, $this->saving);
    }

    /** Unknown/disabled sites, schema columns and a later malformed locale fail before SEO reads/writes. @since 1.4.0 */
    #[DataProvider('invalidSubmissions')]
    public function testInvalidPayloadHasNoPartialEffects(array $extra): void
    {
        $before = $this->rows()->orderBy('seoid')->get()->all();
        $data = ['resource_id' => 42, 'uk' => ['meta_title' => 'First must not save', 'domain_key' => 'alpha'], 'en' => $extra];
        $connection = $this->database->getConnection();
        $connection->enableQueryLog(); $connection->flushQueryLog();
        try { $this->writer->updateSeoFields($data); self::fail('Expected validation failure'); }
        catch (UnprocessableEntityHttpException $exception) { self::assertSame(422, $exception->getStatusCode()); }
        $queries = $connection->getQueryLog(); $connection->disableQueryLog();
        self::assertSame([], array_values(array_filter($queries, static fn ($q) => str_contains($q['query'], 'seo_payload_s_seo'))));
        self::assertEquals($before, $this->rows()->orderBy('seoid')->get()->all());
        self::assertSame(0, $this->saving);
    }

    /** @return array<string,array{array}> Syntactically valid DB columns still require semantic validation. @since 1.4.0 */
    public static function invalidSubmissions(): array
    {
        return ['extension' => [['custom_extension' => 'changed']], 'timestamp' => [['created_at' => 'tomorrow']],
            'disabled' => [['domain_key' => 'disabled', 'meta_title' => 'x']], 'unknown site' => [['domain_key' => 'unknown', 'meta_title' => 'x']],
            'enum' => [['robots' => 'bad']], 'JSON' => [['structured_data' => '[broken']], 'array string' => [['meta_title' => []]],
            'precision' => [['priority' => '0.55']]];
    }

    /** A native second-language SQL failure rolls back the first update and its timestamp. @since 1.4.0 */
    public function testDatabaseFailureRollsBackAllSubmittedLanguages(): void
    {
        $before = $this->rows()->orderBy('seoid')->get()->all();
        $this->database->getConnection()->statement("CREATE TRIGGER payload_fail BEFORE UPDATE ON seo_payload_s_seo WHEN NEW.lang = 'en' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try {
            $this->writer->updateSeoFields(['resource_id' => 42, 'uk' => ['meta_title' => 'First'], 'en' => ['meta_title' => 'Second']]);
            self::fail('Expected SQL rejection');
        } catch (\Illuminate\Database\QueryException) { self::assertEquals($before, $this->rows()->orderBy('seoid')->get()->all()); }
        self::assertSame(2, $this->saving);
    }

    /** A model observer veto on the second group rolls back the first successful save too. @since 1.4.0 */
    public function testObserverVetoRollsBackTheWholeSubmission(): void
    {
        $before = $this->rows()->orderBy('seoid')->get()->all();
        sSeoModel::saving(static fn ($model) => $model->lang === 'en' ? false : null);
        try {
            $this->writer->updateSeoFields(['resource_id' => 42, 'uk' => ['meta_title' => 'First'], 'en' => ['meta_title' => 'Second']]);
            self::fail('Expected model save veto');
        } catch (\RuntimeException $exception) { self::assertSame('Resource SEO save was rejected.', $exception->getMessage()); }
        self::assertEquals($before, $this->rows()->orderBy('seoid')->get()->all());
    }

    /** JSON retains object/list shape, keys, big numbers, false/zero/null and differing large integers. @since 1.4.0 */
    public function testJsonTextIsStoredExactlyWithoutCastPrecisionLoss(): void
    {
        $first = '{"id":92233720368547758070,"empty":{},"a":[0,false,null]}';
        $second = '{"id":92233720368547758071,"empty":{},"a":[0,false,null]}';
        foreach ([$first, $second] as $json) {
            $this->writer->updateSeoFields(['resource_id' => 42, 'base' => ['structured_data' => $json, 'extra_meta' => $json]]);
            $row = $this->rows()->where('resource_id', 42)->where('lang', 'uk')->first();
            self::assertSame($json, $row->structured_data); self::assertSame($json, $row->extra_meta);
        }
        $this->writer->updateSeoFields(['resource_id' => 42, 'base' => ['structured_data' => ['named' => ['zero' => 0, 'flag' => false, 'null' => null]]]]);
        self::assertSame('{"named":{"zero":0,"flag":false,"null":null}}', $this->rows()->where('resource_id', 42)->where('lang', 'uk')->value('structured_data'));
        $model = sSeoModel::where('resource_id', 42)->where('lang', 'uk')->first();
        self::assertSame(['named' => ['zero' => 0, 'flag' => false, 'null' => null]], $model->structured_data);
        $this->writer->updateSeoFields(['resource_id' => 42, 'base' => ['structured_data' => '', 'last_modified' => null, 'exclude_from_sitemap' => '0']]);
        self::assertSame('[]', $this->rows()->where('resource_id', 42)->where('lang', 'uk')->value('structured_data'));
    }

    /** The real hidden field submits the displayed resource site, preserving the legacy fallback. @since 1.4.0 */
    public function testHiddenDomainUsesTheViewContextBeforeAmbientSite(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/views/partials/fieldsBlock.blade.php');
        $lines = array_values(array_filter(explode("\n", $source), static fn ($line) => str_contains($line, '[domain_key]"')));
        self::assertCount(1, $lines);
        $compiled = (new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir()))->compileString($lines[0]);
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturn('beta');
        Context::$core = $core;
        $fieldLang = 'uk';
        foreach (['alpha', null] as $domain_key) {
            ob_start();
            try { eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\ResourcePayload; ?>' . $compiled); }
            finally { $html = ob_get_clean(); }
            self::assertStringContainsString('name="sseo[uk][domain_key]"', $html);
            self::assertStringContainsString('value="' . ($domain_key ?? 'beta') . '"', $html);
        }
    }

    /** Return only the memory connection's prefixed SEO table. @since 1.4.0 */
    private function rows(): \Illuminate\Database\Query\Builder { return $this->database->getConnection()->table('s_seo'); }
}
