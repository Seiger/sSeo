<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapFileWriter;

/** Drive two real PHP processes through the actual generator, without CMS/HTTP/database startup. @since 1.4.0 */
class SitemapGenerationProcessesTest extends TestCase
{
    private string $root;
    private const OLD = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.test/old</loc></url></urlset>';

    /** Allocate a private existing sitemap for each deterministic process ordering. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-generation-processes-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700); file_put_contents($this->root . '/sitemap.xml', self::OLD);
    }

    /** Remove only parent-owned artifacts after all children have been closed. @since 1.4.0 */
    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') as $file) { unlink($file); }
        foreach (glob($this->root . '/.*.tmp') as $file) { unlink($file); }
        rmdir($this->root);
    }

    /** B finishes first; A can never replace B or revive after any admitted B failure. @since 1.4.0 */
    #[DataProvider('newerOutcomes')]
    public function testOlderGenerationCannotPublishAfterNewerAttempt(string $mode, ?string $failure): void
    {
        $children = [];
        try {
            $children['A'] = $this->start('A', 'success');
            $this->waitFor($this->root . '/A-ready');
            self::assertSame(self::OLD, file_get_contents($this->root . '/sitemap.xml'));
            $children['B'] = $this->start('B', $mode);
            $this->waitFor($this->root . '/B-ready');
            self::assertNotSame(file_get_contents($this->root . '/A-ready'), file_get_contents($this->root . '/B-ready'));
            file_put_contents($this->root . '/release-B', 'release');
            $child = $children['B']; unset($children['B']); $result = $this->collect($child);
            self::assertSame($failure, $result['failure']);
            self::assertSame($failure === null ? true : null, $result['published']);
            $afterB = file_get_contents($this->root . '/sitemap.xml');
            if ($failure === null) { $this->assertLoc($afterB, 'https://example.test/B'); }
            else { self::assertSame(self::OLD, $afterB); }
            file_put_contents($this->root . '/release-A', 'release');
            $child = $children['A']; unset($children['A']); $result = $this->collect($child);
            self::assertNull($result['failure']);
            self::assertFalse($result['published']);
            self::assertSame(['sSeo sitemap generation skipped: superseded.'], $result['diagnostics']);
            self::assertSame($afterB, file_get_contents($this->root . '/sitemap.xml'));
            self::assertSame([], glob($this->root . '/.*.tmp'));
            // A fresh admitted attempt recovers after B's query/budget/write failure.
            $writer = new SitemapFileWriter($this->root, $this->root . '/storage');
            self::assertTrue($writer->publishGeneration($writer->begin($this->root . '/sitemap.xml'), self::OLD));
            self::assertSame(self::OLD, file_get_contents($this->root . '/sitemap.xml'));
        } finally {
            foreach (['A', 'B'] as $job) { file_put_contents($this->root . '/release-' . $job, 'release'); }
            foreach ($children as [$process, $pipes]) {
                if (proc_get_status($process)['running']) { proc_terminate($process); }
                foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
                proc_close($process);
            }
        }
    }

    /** @return array<string,array{string,?string}> Success and three independent newer failure stages. @since 1.4.0 */
    public static function newerOutcomes(): array
    {
        return ['newer success' => ['success', null], 'newer query failure' => ['query', \RuntimeException::class],
            'newer budget failure' => ['budget', \Seiger\sSeo\Support\SitemapWriteLimitExceeded::class],
            'newer rename failure' => ['rename', \Seiger\sSeo\Support\SitemapWriteException::class]];
    }

    /** Start a child through an argument array with full PHP diagnostics and no shell. @since 1.4.0 */
    private function start(string $job, string $mode): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/sitemap-generation-worker.php', $this->root, $job, $mode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process); fclose($pipes[0]); unset($pipes[0]);
        return [$process, $pipes];
    }

    /** Bound local barrier waits without relying on process-start wall-clock ordering. @since 1.4.0 */
    private function waitFor(string $path): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        while (!is_file($path)) {
            if (hrtime(true) >= $deadline) { self::fail('Generation worker did not reach its registered resource read'); }
            usleep(1000); clearstatcache(true, $path);
        }
    }

    /** Check exit and stderr separately from the controlled generation outcome. @since 1.4.0 */
    private function collect(array $child): array
    {
        [$process, $pipes] = $child;
        $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process);
        self::assertSame('', $errors); self::assertSame(0, $exit);
        return json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    }

    /** Verify complete XML using native offline parsing without entity expansion. @since 1.4.0 */
    private function assertLoc(string $xml, string $expected): void
    {
        $document = new \DOMDocument(); self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertNull($document->doctype);
        self::assertSame($expected, $document->getElementsByTagName('loc')->item(0)->textContent);
    }
}
