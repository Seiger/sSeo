<?php

namespace Seiger\sSeo\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\DirectoryCreationException;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapWriteException;

/** Test sitemap target policy and checked replacement only within disposable roots. @since 1.4.0 */
class SitemapFileWriterTest extends TestCase
{
    private string $root;
    private const OLD_XML = '<?xml version="1.0"?><urlset><url><loc>old</loc></url></urlset>';
    private const NEW_XML = '<?xml version="1.0"?><urlset><url><loc>new &amp; complete</loc></url></urlset>';

    /** Allocate sibling base/storage/outside directories with no CMS constructor. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-sitemap-write-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        mkdir($this->root . '/base', 0700);
        mkdir($this->root . '/outside', 0700);
    }

    /** Remove owned entries without following links out of the private directory. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** Readers retain old complete XML while a short-writing publisher holds its lock. @since 1.4.0 */
    public function testCheckedPublicationRetainsOldXmlUntilRename(): void
    {
        $path = $this->root . '/base/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        chmod($path, 0640);
        $writer = $this->writer();
        $writer->chunk = 7;
        $writer->observe = function ($function, $arguments) use ($path): void {
            if (in_array($function, ['fwrite', 'fflush', 'fsync', 'rename'], true)) {
                self::assertSame(self::OLD_XML, file_get_contents($path));
            }
            if ($function === 'fwrite') { self::assertSame(0600, fstat($arguments[0])['mode'] & 0777); }
            if ($function === 'rename') {
                self::assertSame(dirname($path), dirname($arguments[0]));
                self::assertSame(self::NEW_XML, file_get_contents($arguments[0]));
                $lock = fopen($path . '.lock', 'c+b');
                self::assertFalse(flock($lock, LOCK_EX | LOCK_NB));
                fclose($lock);
            }
        };
        $writer->publish($path, self::NEW_XML);
        self::assertSame(self::NEW_XML, file_get_contents($path));
        self::assertSame(0640, fileperms($path) & 0777);
        self::assertGreaterThan(1, $writer->calls['fwrite']);
        self::assertSame(1, $writer->calls['rename']);
        $this->assertCleanAndUnlocked($path);
    }

    /** Every failed boundary preserves existing XML, or leaves an absent target absent. @since 1.4.0 */
    #[DataProvider('failures')]
    public function testIoFailureDoesNotPublish(string $function, int $occurrence, mixed $result, bool $existing): void
    {
        $path = $this->root . '/base/sitemap.xml';
        if ($existing) { file_put_contents($path, self::OLD_XML); }
        $writer = $this->writer();
        $writer->chunk = 5;
        $writer->failure = [$function, $occurrence, $result];
        try { $writer->publish($path, self::NEW_XML); self::fail('Expected checked publication failure'); }
        catch (SitemapWriteException $exception) { self::assertNotNull($exception->getPrevious()); }
        if ($existing) { self::assertSame(self::OLD_XML, file_get_contents($path)); }
        else { self::assertFileDoesNotExist($path); }
        $this->assertCleanAndUnlocked($path);
    }

    /** @return iterable<string,array{string,int,mixed,bool}> False results and partial-then-zero writes. @since 1.4.0 */
    public static function failures(): iterable
    {
        $cases = [['fopen', 1, false], ['flock', 1, false], ['fopen', 2, false], ['chmod', 1, false],
            ['fwrite', 1, false], ['fwrite', 2, 0], ['fflush', 1, false], ['chmod', 2, false],
            ['fsync', 1, false], ['fclose', 1, false], ['rename', 1, false]];
        foreach ([false, true] as $existing) {
            foreach ($cases as $index => $case) { yield "existing=$existing boundary=$index" => [...$case, $existing]; }
        }
        yield 'existing mode read' => ['fileperms', 1, false, true];
    }

    /** Candidate syntax and layout are checked without creating even missing storage. @since 1.4.0 */
    #[DataProvider('invalidPaths')]
    public function testInvalidTargetsHaveNoFilesystemEffects(string $relative): void
    {
        $candidate = str_replace('{root}', $this->root, $relative);
        try { $this->writer()->publish($candidate, self::NEW_XML); self::fail('Expected path rejection'); }
        catch (InvalidArgumentException) { self::assertDirectoryDoesNotExist($this->root . '/storage'); }
        self::assertSame([], glob($this->root . '/base/*'));
    }

    /** @return iterable<string,array{string}> Wrappers, traversal, adjacent roots and invalid site keys. @since 1.4.0 */
    public static function invalidPaths(): iterable
    {
        foreach (['relative/sitemap.xml', 'https://example.test/sitemap.xml', 'file://{root}/base/sitemap.xml',
            'php://filter/resource={root}/base/sitemap.xml', '{root}/outside/sitemap.xml', '{root}/base2/sitemap.xml',
            '{root}/base/other.xml', '{root}/base/site/sitemap.xml', '{root}/base/../outside/sitemap.xml',
            '{root}/base/./sitemap.xml', '{root}/base/sitemap.xml/', '{root}/base/sitemap.xml?x',
            '{root}/base/sitemap.xml#x', "{root}/base/sitemap.xml\0", '{root}/storage/sitemap.xml',
            '{root}/storage/a/b/sitemap.xml', '{root}/storage/../outside/sitemap.xml',
            '{root}/storage/a.b/sitemap.xml', '{root}/storage/NUL/sitemap.xml',
            '{root}/storage/COM1/sitemap.xml', '{root}/storage/a%2fb/sitemap.xml',
            '{root}/storage/a\\b/sitemap.xml'] as $candidate) { yield $candidate => [$candidate]; }
    }

    /** Site/target/lock aliases cannot redirect a fixed sitemap write outside its root. @since 1.4.0 */
    #[DataProvider('linkTargets')]
    public function testLinkedOrSpecialPathsAreRejected(string $kind, bool $dangling): void
    {
        mkdir($this->root . '/storage', 0700);
        file_put_contents($this->root . '/outside/sitemap.xml', self::OLD_XML);
        $path = $this->root . '/storage/alpha/sitemap.xml';
        if ($kind === 'site') {
            symlink($this->root . '/outside' . ($dangling ? '/missing' : ''), $this->root . '/storage/alpha');
        } else {
            mkdir(dirname($path), 0700);
            $entry = $kind === 'lock' ? $path . '.lock' : $path;
            if ($kind === 'directory') { mkdir($entry, 0700); }
            else { symlink($this->root . '/outside/' . ($dangling ? 'missing' : 'sitemap.xml'), $entry); }
        }
        try { $this->writer()->publish($path, self::NEW_XML); self::fail('Expected unsafe target rejection'); }
        catch (InvalidArgumentException) { self::assertSame(self::OLD_XML, file_get_contents($this->root . '/outside/sitemap.xml')); }
        self::assertFileDoesNotExist($this->root . '/outside/missing');
    }

    /** @return iterable<string,array{string,bool}> Static links including dangling aliases and directory targets. @since 1.4.0 */
    public static function linkTargets(): iterable
    {
        foreach (['site', 'file', 'lock'] as $kind) {
            foreach ([false, true] as $dangling) { yield "$kind dangling=$dangling" => [$kind, $dangling]; }
        }
        yield 'directory' => ['directory', false];
    }

    /** Trusted configured root symlinks accept either configured or canonical spellings. @since 1.4.0 */
    public function testTrustedRootAliasesAndSiteDirectoryModes(): void
    {
        symlink($this->root . '/base', $this->root . '/alias');
        $writer = new SitemapFileWriter($this->root . '/alias', $this->root . '/storage', 'invalid');
        $writer->publish($this->root . '/alias/sitemap.xml', self::OLD_XML);
        $writer->publish($this->root . '/base/sitemap.xml', self::NEW_XML);
        self::assertSame(self::NEW_XML, file_get_contents($this->root . '/base/sitemap.xml'));
        $previous = umask(0027);
        try {
            $path = $writer->siteDestination('alpha_2');
            self::assertDirectoryDoesNotExist(dirname($path));
            $writer->publish($path, self::NEW_XML);
            self::assertSame(0750, fileperms(dirname($path)) & 0777);
            self::assertSame(0640, fileperms($path) & 0777);
            self::assertSame(0027, umask());
        } finally { umask($previous); }
    }

    /** Read-only targets and obstructed roots fail without replacing old content. @since 1.4.0 */
    public function testReadOnlyTargetAndDirectoryObstruction(): void
    {
        $path = $this->root . '/base/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        chmod($path, 0444);
        try { $this->writer()->publish($path, self::NEW_XML); self::fail('Expected readonly failure'); }
        catch (SitemapWriteException) { self::assertSame(self::OLD_XML, file_get_contents($path)); }
        file_put_contents($this->root . '/storage', 'obstruction');
        try { $this->writer()->siteDestination('alpha'); self::fail('Expected obstructed root'); }
        catch (DirectoryCreationException) { self::assertSame('obstruction', file_get_contents($this->root . '/storage')); }
    }

    /** An unregistered alias to a trusted root cannot create a new trust anchor. @since 1.4.0 */
    public function testUntrustedAliasToAllowedRootIsRejected(): void
    {
        $path = $this->root . '/base/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        symlink($this->root . '/base', $this->root . '/outside-alias');
        try { $this->writer()->publish($this->root . '/outside-alias/sitemap.xml', self::NEW_XML); self::fail('Expected unregistered alias rejection'); }
        catch (InvalidArgumentException) { self::assertSame(self::OLD_XML, file_get_contents($path)); }
        self::assertFileDoesNotExist($path . '.lock');
    }

    /** Sharing a transport never expands either concrete writer's fixed filenames. @since 1.4.0 */
    public function testTextAndXmlFilenamePoliciesRemainSeparate(): void
    {
        foreach ([[$this->writer(), 'robots.txt'], [new \Seiger\sSeo\Support\SeoTextFileWriter(), 'sitemap.xml']] as [$writer, $filename]) {
            try { $writer->write($this->root . '/base', $filename, self::NEW_XML); self::fail('Expected filename rejection'); }
            catch (InvalidArgumentException) { self::assertFileDoesNotExist($this->root . '/base/' . $filename); }
        }
        self::assertSame([], glob($this->root . '/base/*'));
    }

    /** Configured storage aliases accept their canonical spelling without trusting child symlinks. @since 1.4.0 */
    public function testCanonicalStorageAnchorIsAccepted(): void
    {
        mkdir($this->root . '/storage-real', 0700);
        symlink($this->root . '/storage-real', $this->root . '/storage');
        $writer = $this->writer();
        $writer->publish($this->root . '/storage-real/alpha/sitemap.xml', self::NEW_XML);
        self::assertSame(self::NEW_XML, file_get_contents($this->root . '/storage-real/alpha/sitemap.xml'));
    }

    /** A real native warning is retained as the cause; diagnostics remain fully enabled. @since 1.4.0 */
    public function testNativeRenameFailureIsChecked(): void
    {
        $path = $this->root . '/base/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        $writer = $this->writer();
        $writer->nativeRenameFailure = true;
        $level = error_reporting();
        try { $writer->publish($path, self::NEW_XML); self::fail('Expected native warning conversion'); }
        catch (SitemapWriteException $exception) { self::assertInstanceOf(\ErrorException::class, $exception->getPrevious()); }
        self::assertSame($level, error_reporting());
        self::assertSame(self::OLD_XML, file_get_contents($path));
        $this->assertCleanAndUnlocked($path);
    }

    /** Two native PHP processes publish old -> complete A -> complete B under the same lock. @since 1.4.0 */
    public function testConcurrentProcessesSerializeCompletePublications(): void
    {
        $directory = $this->root . '/base';
        $path = $directory . '/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        $children = [];
        try {
            $children['A'] = $this->startWorker($directory, 'A');
            $this->waitForSignal($directory . '/A-rename-ready');
            self::assertSame(self::OLD_XML, file_get_contents($path));
            $children['B'] = $this->startWorker($directory, 'B');
            $this->waitForSignal($directory . '/B-lock-attempt');
            self::assertFileDoesNotExist($directory . '/B-lock-acquired');
            $lock = fopen($path . '.lock', 'c+b');
            self::assertFalse(flock($lock, LOCK_EX | LOCK_NB));
            fclose($lock);
            self::assertSame(self::OLD_XML, file_get_contents($path));
            file_put_contents($directory . '/release-A', 'release');
            $this->waitForSignal($directory . '/B-rename-ready');
            self::assertFileExists($directory . '/B-lock-acquired');
            $this->assertCompleteWorkerXml($path, 'A');
            file_put_contents($directory . '/release-B', 'release');
            foreach ($children as $job => [$process, $pipes]) {
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($process);
                unset($children[$job]);
                self::assertSame('', $stderr);
                self::assertSame(0, $exit);
                self::assertSame('saved:' . $job, $stdout);
            }
            $this->assertCompleteWorkerXml($path, 'B');
            $this->assertCleanAndUnlocked($path);
        } finally {
            foreach (['A', 'B'] as $job) { file_put_contents($directory . '/release-' . $job, 'release'); }
            foreach ($children as [$process, $pipes]) {
                if (proc_get_status($process)['running']) { proc_terminate($process); }
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
    }

    /** Start one PHP child with full diagnostics and argument-array execution, without a shell. @since 1.4.0 */
    private function startWorker(string $root, string $job): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/sitemap-publication-worker.php', $root, $job],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        unset($pipes[0]);
        return [$process, $pipes];
    }

    /** Wait only for an owned local barrier, with a finite monotonic deadline. @since 1.4.0 */
    private function waitForSignal(string $path): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        while (!is_file($path)) {
            if (hrtime(true) >= $deadline) { self::fail('Native publication worker did not reach its barrier'); }
            usleep(1000);
            clearstatcache(true, $path);
        }
    }

    /** Parse the exact expected complete document without entity expansion or network. @since 1.4.0 */
    private function assertCompleteWorkerXml(string $path, string $job): void
    {
        $xml = file_get_contents($path);
        self::assertSame('<?xml version="1.0"?><urlset><url><loc>' . str_repeat($job, 16384) . '</loc></url></urlset>', $xml);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertNull($document->doctype);
        self::assertSame(str_repeat($job, 16384), $document->getElementsByTagName('loc')->item(0)->textContent);
    }

    /** Keep low-level test seams on the production path/publication implementation. @since 1.4.0 */
    private function writer(): ObservedSitemapWriter { return new ObservedSitemapWriter($this->root . '/base', $this->root . '/storage'); }

    /** Verify stage cleanup and lock release independently of content assertions. @since 1.4.0 */
    private function assertCleanAndUnlocked(string $path): void
    {
        self::assertSame([], glob(dirname($path) . '/.*.tmp'));
        $lock = fopen($path . '.lock', 'c+b');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        fclose($lock);
    }
}

/** Observe checked native operations and inject one deterministic transport failure. @since 1.4.0 */
class ObservedSitemapWriter extends SitemapFileWriter
{
    public array $calls = [];
    public ?array $failure = null;
    public ?Closure $observe = null;
    public ?int $chunk = null;
    public bool $nativeRenameFailure = false;

    /** Preserve the shared protocol while testing short writes and every failure boundary. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $this->calls[$function] = ($this->calls[$function] ?? 0) + 1;
        if ($this->observe !== null) { ($this->observe)($function, $arguments); }
        if ($this->failure !== null && [$function, $this->calls[$function]] === array_slice($this->failure, 0, 2)) { return $this->failure[2]; }
        if ($function === 'fwrite' && $this->chunk !== null) { $arguments[1] = substr($arguments[1], 0, $this->chunk); }
        if ($function === 'rename' && $this->nativeRenameFailure) { $arguments[0] .= '.missing'; }
        return parent::io($function, ...$arguments);
    }
}
