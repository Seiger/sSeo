<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\sSeo;
use Seiger\sSeo\Support\SitemapQueue;
use Seiger\sSeo\Tests\Fixtures\Queue\{Context, Contract, Publisher, Registry, Runner, Task, Worker};
use Seiger\sSeo\Workers\SitemapWorker;

/** Isolate the optional sTask contract and verify both execution paths of the real wrapper. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SitemapQueueTest extends TestCase
{
    private sSeo $seo;
    private Manager $db;

    /** Only the final publisher is substituted. No real CMS credentials or task database are used. @since 1.4.0 */
    protected function setUp(): void
    {
        require dirname(__DIR__) . '/Fixtures/SitemapQueueContext.php';
        define('EVO_STORAGE_PATH', sys_get_temp_dir() . '/sseo-queue-' . bin2hex(random_bytes(8)) . '/');
        Context::$cms = new Context();
        class_alias(Publisher::class, \Seiger\sSeo\Controllers\sSeoController::class);
        $this->seo = new sSeo();
    }

    /** Release only the queue file and directory owned by this test process. @since 1.4.0 */
    protected function tearDown(): void
    {
        if (is_file(EVO_STORAGE_PATH . 'sseo/sitemap.queue')) { unlink(EVO_STORAGE_PATH . 'sseo/sitemap.queue'); }
        if (is_dir(EVO_STORAGE_PATH . 'sseo')) { rmdir(EVO_STORAGE_PATH . 'sseo'); }
        if (is_dir(EVO_STORAGE_PATH)) { rmdir(EVO_STORAGE_PATH); }
    }

    /** Load optional class names only in processes exercising a registered runner. @since 1.4.0 */
    private function installRunner(): void
    {
        class_alias(Runner::class, \Seiger\sTask\Facades\sTask::class);
        class_alias(Runner::class, \Seiger\sTask\sTask::class);
        class_alias(Worker::class, \Seiger\sTask\Workers\BaseWorker::class);
        class_alias(Contract::class, \Seiger\sTask\Contracts\TaskInterface::class);
        class_alias(Registry::class, \Seiger\sTask\Models\sWorker::class);
        class_alias(Task::class, \Seiger\sTask\Models\sTaskModel::class);
        $this->db = new Manager();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();
        $db = $this->db->getConnection();
        $db->statement('CREATE TABLE workers(id INTEGER PRIMARY KEY, identifier TEXT UNIQUE, class TEXT, scope TEXT, active INTEGER, position INTEGER, settings TEXT, hidden INTEGER)');
        $db->statement('CREATE TABLE tasks(id INTEGER PRIMARY KEY, identifier TEXT, action TEXT, meta TEXT, status INTEGER, progress INTEGER)');
    }

    /** Check optional discovery against the actual CMS dependencies in each CI profile. @since 1.4.0 */
    public function testWorkerDiscovery(): void
    {
        if (!class_exists(\Seiger\sTask\sTask::class)) {
            self::assertFalse(class_exists(SitemapWorker::class));
            $this->seo->generateSitemap(20);
            self::assertSame(['https://shop.test/evo/'], Context::$published);
            return;
        }
        $worker = (new \ReflectionClass(SitemapWorker::class))->newInstanceWithoutConstructor();
        self::assertInstanceOf(\Seiger\sTask\Contracts\TaskInterface::class, $worker);
        self::assertSame(SitemapQueue::IDENTIFIER, $worker->identifier());
        self::assertSame('sseo', $worker->scope());
    }

    /** One follow-up covers an edit during a running generation, including after that job finishes. @since 1.4.0 */
    public function testCoalescesWithoutLosingLaterSaves(): void
    {
        $this->installRunner();
        $this->seo->generateSitemap(20);
        $this->seo->generateSitemap(33);
        self::assertSame(SitemapWorker::class, Registry::sole()->class);
        $task = Task::sole();
        self::assertSame(['root' => null], $task->meta);
        self::assertSame('generate', $task->action);
        $task->update(['status' => 50]);
        $this->seo->generateSitemap(9);
        $this->seo->generateSitemap(10);
        self::assertCount(2, Task::all());
        self::assertSame([], Context::$published);
        Context::$cms->setConfig('site_url', 'http://localhost/');
        (new SitemapWorker())->taskGenerate($task, $task->meta);
        self::assertSame(['https://shop.test/evo/'], Context::$published);
        self::assertSame('http://localhost/', Context::$cms->getConfig('site_url'));
        self::assertSame(100, $task->refresh()->progress);
        Context::$cms->setConfig('site_url', 'https://shop.test/evo/');
        $this->seo->generateSitemap(11);
        self::assertSame(2, Task::count());
        self::assertSame(1, Task::where('status', 10)->count());
    }

    /** Respect expired heartbeats, disabled or conflicting workers and failed registration. @since 1.4.0 */
    public function testSynchronousFallback(): void
    {
        $this->installRunner();
        Context::$heartbeat = false;
        $this->seo->generateSitemap(20);
        self::assertSame(0, Registry::count());
        Context::$heartbeat = true;
        $worker = Registry::create(['identifier' => SitemapQueue::IDENTIFIER, 'active' => 0, 'class' => SitemapWorker::class]);
        $this->seo->generateSitemap(20);
        self::assertSame(0, $worker->refresh()->active);
        $worker->update(['active' => 1, 'class' => 'OtherWorker']);
        $this->seo->generateSitemap(20);
        self::assertSame(0, Task::count());
        $this->db->getConnection()->statement('DROP TABLE workers');
        $this->seo->generateSitemap(20);
        self::assertCount(4, Context::$published);
    }

    /** Isolate site roots and retire stale work without publishing a different layout. @since 1.4.0 */
    public function testMultisiteAndDisabledGeneration(): void
    {
        $this->installRunner();
        Context::$cms->setConfig('check_sMultisite', true);
        foreach ([0, 10, 20, 21] as $id) { $this->seo->generateSitemap($id); }
        self::assertSame([['root' => 42], ['root' => 0]], Task::orderBy('id')->get()->pluck('meta')->all());
        foreach (Task::all() as $task) { (new SitemapWorker())->taskGenerate($task, $task->meta); }
        self::assertSame([42, 0], Context::$published);
        $this->seo->generateSitemap(15);
        Context::$enabled = false;
        $this->seo->generateSitemap(30);
        $task = Task::where('status', 10)->sole();
        (new SitemapWorker())->taskGenerate($task, $task->meta);
        self::assertSame(80, $task->refresh()->status);
        self::assertSame([42, 0], Context::$published);
    }

    /** Invalid descriptors and unregistered origins must never redirect the publisher. @since 1.4.0 */
    public function testWorkerDoesNotTrustTaskOriginsOrInvalidRoots(): void
    {
        $this->installRunner();
        $this->seo->generateSitemap(20);
        $task = Task::sole();
        $worker = new SitemapWorker();
        foreach ([[], ['root' => '../site'], ['root' => -1]] as $options) {
            try {
                $worker->taskGenerate($task, $options);
                self::fail('Expected invalid root rejection.');
            } catch (\InvalidArgumentException) {
                self::assertSame([], Context::$published);
            }
        }
        Context::$cms->setConfig('valid_hostnames', 'changed.test');
        try {
            $worker->taskGenerate($task, $task->meta + ['url' => 'https://changed.test/']);
            self::fail('The old base is no longer registered.');
        } catch (\RuntimeException $error) {
            self::assertSame('Invalid public sitemap URL.', $error->getMessage());
        }
        self::assertSame([], Context::$published);
        self::assertSame(10, $task->refresh()->status);
    }

    /** Fail through the runner, restoring the CLI host without acknowledging failed output. @since 1.4.0 */
    public function testFailureIsNotFinished(): void
    {
        $this->installRunner();
        $this->seo->generateSitemap(20);
        Context::$fail = true;
        Context::$cms->setConfig('site_url', 'http://localhost/');
        $task = Task::sole();
        try {
            (new SitemapWorker())->taskGenerate($task, $task->meta);
            self::fail('Expected publication failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('publication failed', $error->getMessage());
        }
        self::assertSame('http://localhost/', Context::$cms->getConfig('site_url'));
        self::assertSame(10, $task->refresh()->status);
    }
}
