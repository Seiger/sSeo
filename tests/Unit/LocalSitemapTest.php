<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use EvolutionCMS\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Seiger\sSeo\Support\LocalSitemapPolicy;
use Seiger\sSeo\Support\Sitemaper;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context as ManagerContext;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Context;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Probe;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Wrapper;

require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';
require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/**
 * Check root/child containment and both real parsers with tiny disposable local files.
 *
 * A recording wrapper and entity loader perform no I/O. No HTTP, DNS, application
 * bootstrap, installed config, site DB or production sitemap is used by these tests.
 *
 * @since 1.4.0
 */
class LocalSitemapTest extends TestCase
{
    private string $root;
    private string $allowed;
    private array $files = [];
    private array $directories = [];
    private array $previous;

    /**
     * Isolate cache/config/observer state and create sibling allowed/forbidden trees.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $runtime = new ReflectionProperty(Sitemaper::class, 'runtime');
        $this->previous = [Cache::getFacadeRoot(), $runtime->getValue(), Context::$directories,
            Context::$opened, Context::$xmlReader, Context::$wrapperAttempts, Context::$streams];
        Cache::swap(new Repository(new ArrayStore()));
        $runtime->setValue(null, []);
        $temporary = tempnam(sys_get_temp_dir(), 'sseo-local-sitemap-');
        self::assertNotFalse($temporary);
        unlink($temporary);
        $this->root = $temporary;
        mkdir($this->root);
        $this->allowed = $this->directory('allowed');
        $this->directory('allowed-sibling');
        $this->directory('outside');
        Context::$directories = [$this->allowed];
        Context::$opened = [];
        Context::$streams = [];
        Context::$wrapperAttempts = [];
        Context::$xmlReader = true;
        self::assertTrue(stream_wrapper_register('sseo-probe', Wrapper::class));
    }

    /**
     * Remove only tracked files/directories and restore every shared parser fixture state.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        stream_wrapper_unregister('sseo-probe');
        foreach (array_reverse($this->files) as $path) {
            if (is_link($path) || is_file($path)) { unlink($path); }
        }
        foreach (array_reverse($this->directories) as $path) { rmdir($path); }
        rmdir($this->root);
        [$cache, $runtime, $directories, $opened, $xmlReader, $attempts, $streams] = $this->previous;
        Cache::swap($cache);
        (new ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, $runtime);
        Context::$directories = $directories; Context::$opened = $opened;
        Context::$xmlReader = $xmlReader; Context::$wrapperAttempts = $attempts;
        Context::$streams = $streams;
    }

    /**
     * Reject forbidden source syntax and paths in every public entry before content I/O.
     *
     * @param string $source Inert raw path or URI with an optional outside-path marker.
     * @since 1.4.0
     */
    #[DataProvider('deniedRoots')]
    public function testAllEntryPointsDenyForbiddenRoots(string $source): void
    {
        $outside = $this->file('outside/secret.xml', $this->urlset('https://example.test/secret'));
        $sibling = $this->file('allowed-sibling/secret.xml', $this->urlset('https://example.test/sibling'));
        $source = str_replace(['{OUTSIDE}', '{SIBLING}', '{ALLOWED}'], [$outside, $sibling, $this->allowed], $source);
        foreach ([true, false] as $xmlReader) {
            Context::$xmlReader = $xmlReader;
            self::assertSame(0, Probe::count($source));
            self::assertSame([], iterator_to_array(Probe::eachUrl($source)));
            self::assertSame('unknown', Probe::detectType($source));
        }
        self::assertSame([], Context::$opened);
        self::assertSame([], Context::$wrapperAttempts);
    }

    /**
     * Release parent/child file handles when a caller stops iteration after one URL.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testInterruptedIterationClosesLocalStreams(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->file('allowed/part.xml', $this->urlset('https://example.test/first'));
        $index = $this->file('allowed/index.xml', $this->index(['part.xml']));
        $iterator = Probe::eachUrl($index);
        $iterator->rewind();
        self::assertSame('https://example.test/first', $iterator->current());
        self::assertCount(2, Context::$streams);
        unset($iterator);
        foreach (Context::$streams as $stream) { self::assertFalse(is_resource($stream)); }
    }

    /**
     * Cover URI/wrapper, network-share, drive-relative, controls and containment boundaries.
     *
     * @return iterable<string, array{string}>
     * @since 1.4.0
     */
    public static function deniedRoots(): iterable
    {
        foreach (['', 'https://sitemap.invalid/index.xml', 'http://sitemap.invalid/index.xml',
            'sseo-probe://index.xml', 'file://{OUTSIDE}', 'php://filter/resource={OUTSIDE}',
            'compress.zlib://{OUTSIDE}', 'phar://{OUTSIDE}', 'data:text/xml,<urlset/>',
            '//server/share/sitemap.xml', '\\server\share\sitemap.xml', 'C:relative.xml',
            "{ALLOWED}/bad\0.xml", "{ALLOWED}/bad\n.xml", '{ALLOWED}/missing.xml',
            '{ALLOWED}', '{OUTSIDE}', '{SIBLING}', '{ALLOWED}/../outside/secret.xml',
            '{ALLOWED}/index.xml?url=1', '{ALLOWED}/index.xml#fragment', 'relative.xml'] as $index => $source) {
            yield 'source-' . $index => [$source];
        }
    }

    /**
     * Use the same traversal policy for relative/absolute children, aliases and gzip.
     *
     * @param bool $xmlReader Whether to exercise XMLReader or the fallback.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testAllowedTraversalRejectsBadChildrenBeforeOpen(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->directory('allowed/sub');
        $part = $this->file('allowed/part.xml', $this->urlset('https://example.test/a?x=1&y=2'));
        $gzip = $this->file('allowed/sub/part.xml.gz', gzencode($this->urlset('https://example.test/b')));
        $outside = $this->file('outside/secret.xml', $this->urlset('https://example.test/secret'));
        $index = $this->file('allowed/index.xml.gz', gzencode($this->index([
            'part.xml', 'sub/../part.xml', $gzip, '../outside/secret.xml', $outside,
            'https://sitemap.invalid/index.xml', 'sseo-probe://child.xml', 'file://' . $part,
            'compress.zlib://' . $gzip, 'index.xml.gz',
        ])));
        self::assertSame(2, Probe::count($index));
        self::assertSame([$index, $part, $gzip], Context::$opened);
        Context::$opened = [];
        self::assertSame(['https://example.test/a?x=1&y=2', 'https://example.test/b'], iterator_to_array(Probe::eachUrl($index)));
        self::assertSame([$index, $part, $gzip], Context::$opened);
        Context::$opened = [];
        self::assertSame('sitemapindex', Probe::detectType($index));
        self::assertSame([$index], Context::$opened);
        self::assertSame([], Context::$wrapperAttempts);
    }

    /**
     * Reject file/directory symlink escapes while deduplicating allowed canonical aliases.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testSymlinksCannotEscapeAllowedDirectories(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $outside = $this->file('outside/secret.xml', $this->urlset('https://example.test/secret'));
        $part = $this->file('allowed/part.xml', $this->urlset('https://example.test/allowed'));
        $escape = $this->root . '/allowed/escape.xml';
        $alias = $this->root . '/allowed/alias.xml';
        $directory = $this->root . '/allowed/linkdir';
        foreach ([[$outside, $escape], [$part, $alias], [$this->root . '/outside', $directory]] as [$target, $link]) {
            self::assertTrue(symlink($target, $link));
            $this->files[] = $link;
        }
        self::assertSame(0, Probe::count($escape));
        $index = $this->file('allowed/index.xml', $this->index(['escape.xml', 'linkdir/secret.xml', 'part.xml', 'alias.xml']));
        self::assertSame(['https://example.test/allowed'], iterator_to_array(Probe::eachUrl($index)));
        self::assertSame([$index, $part], Context::$opened);
        Context::$opened = [];
        self::assertSame('unknown', Probe::detectType($directory . '/secret.xml'));
        self::assertSame([], Context::$opened);
    }

    /**
     * Preserve literal percent/Unicode/space filenames without libxml URI interpretation.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testLocalFilenamesAreNeverUrlDecoded(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $name = 'Київ %2e%2e space & part.xml';
        $part = $this->file('allowed/' . $name, $this->urlset('https://example.test/literal'));
        $index = $this->file('allowed/index.xml', '<sitemapindex><sitemap><loc><![CDATA[' . $name . ']]></loc></sitemap></sitemapindex>');
        self::assertSame(['https://example.test/literal'], iterator_to_array(Probe::eachUrl($index)));
        self::assertSame([$index, $part], Context::$opened);
    }

    /**
     * Maintain case-sensitive siblings and include url entries with no loc in counts.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testCaseSensitivePathsAndEmptyUrlEntries(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->file('allowed/Part.xml', '<urlset><url/><url><loc>https://example.test/upper</loc></url></urlset>');
        $this->file('allowed/part.xml', $this->urlset('https://example.test/lower'));
        $index = $this->file('allowed/index.xml', $this->index(['Part.xml', 'part.xml']));
        self::assertSame(3, Probe::count($index));
        self::assertSame(['https://example.test/upper', 'https://example.test/lower'], iterator_to_array(Probe::eachUrl($index)));
    }

    /**
     * Keep standard UTF-8 BOM, declarations and comments usable through both parsers.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testUtf8DeclarationsAndComments(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $path = $this->file('allowed/bom.xml', "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8"?><!-- fixture -->'
            . $this->urlset('https://example.test/київ'));
        self::assertSame(1, Probe::count($path));
        self::assertSame(['https://example.test/київ'], iterator_to_array(Probe::eachUrl($path)));
        self::assertSame('urlset', Probe::detectType($path));
    }

    /**
     * Reject DTD documents without any entity-loader or custom-wrapper call.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testExternalEntitiesCannotBypassPathPolicy(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $calls = [];
        $before = libxml_get_external_entity_loader();
        libxml_set_external_entity_loader(static function ($public, $system, $context) use (&$calls) {
            $calls[] = $system;
            return null;
        });
        try {
            $outside = $this->file('outside/entity.xml', $this->urlset('https://example.test/secret'));
            $documents = [
                '<!DOCTYPE sitemapindex SYSTEM "sseo-probe://external.dtd">'
                    . '<sitemapindex><sitemap><loc>sseo-probe://child.xml</loc></sitemap></sitemapindex>',
                '<!DOCTYPE urlset [<!ENTITY secret SYSTEM "file://' . $outside . '">]>'
                    . '<urlset><url><loc>&secret;</loc></url></urlset>',
            ];
            foreach ($documents as $number => $document) {
                $path = $this->file('allowed/entities' . $number . '.xml', $document);
                self::assertSame(0, Probe::count($path));
                self::assertSame([], iterator_to_array(Probe::eachUrl($path)));
                self::assertSame('unknown', Probe::detectType($path));
                self::assertSame([], $calls);
                self::assertSame([], Context::$wrapperAttempts);
            }
        } finally {
            libxml_set_external_entity_loader($before);
        }
    }

    /**
     * Validate policy before cache lookup and separate counts when directories are revoked.
     *
     * @param bool $xmlReader Parser branch.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testCacheCannotCarryBroaderPolicyIntoANarrowerOne(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $part = $this->file('allowed/part.xml', $this->urlset('https://example.test/allowed'));
        $outside = $this->file('outside/part.xml', $this->urlset('https://example.test/outside'));
        $index = $this->file('allowed/index.xml', $this->index(['part.xml', $outside]));
        Context::$directories = [$this->allowed, $this->root . '/outside'];
        self::assertSame(2, Probe::count($index));
        Context::$opened = [];
        self::assertSame(2, Probe::count($index));
        self::assertSame([$index, $part, $outside], Context::$opened, 'Cache hits must revalidate current authorized file bytes.');
        Context::$opened = [];
        Context::$directories = [$this->allowed];
        self::assertSame(1, Probe::count($index));
        self::assertNotContains($outside, Context::$opened);
        Context::$directories = [$this->root . '/outside'];
        Context::$opened = [];
        self::assertSame(0, Probe::count($index));
        self::assertSame([], Context::$opened);
    }

    /**
     * Invalid explicit directories fail closed rather than admitting valid-list fragments.
     *
     * @param mixed $policy Raw server configuration.
     * @since 1.4.0
     */
    #[DataProvider('invalidPolicies')]
    public function testMalformedDirectoryPolicyDeniesAll(mixed $policy): void
    {
        $part = $this->file('allowed/part.xml', $this->urlset('https://example.test/allowed'));
        if (is_array($policy)) { $policy = array_map(fn($entry) => $entry === '{ALLOWED}' ? $this->allowed : $entry, $policy); }
        Context::$directories = $policy;
        self::assertSame(0, Probe::count($part));
        self::assertSame([], iterator_to_array(Probe::eachUrl($part)));
        self::assertSame('unknown', Probe::detectType($part));
        self::assertSame([], Context::$opened);
        self::assertSame([], Context::$wrapperAttempts);
    }

    /**
     * Cover malformed types, missing directories, wrappers and mixed valid/invalid lists.
     *
     * @return iterable<string, array{mixed}>
     * @since 1.4.0
     */
    public static function invalidPolicies(): iterable
    {
        foreach ([null, true, false, '/tmp', ['name' => '{ALLOWED}'], ['sseo-probe://root'],
            ['{ALLOWED}', null], [['bad']], ['relative'], ['{ALLOWED}', '/nonexistent-sseo-directory'],
            ['{ALLOWED}', '*'], ['{ALLOWED}', new \stdClass()]] as $index => $policy) {
            yield 'policy-' . $index => [$policy];
        }
    }

    /**
     * Use CMS directories only for an empty option, with explicit config replacing them.
     *
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCmsDefaultDirectoriesAndExplicitOverride(): void
    {
        self::assertFalse(defined('EVO_BASE_PATH'));
        self::assertFalse(defined('EVO_STORAGE_PATH'));
        define('EVO_BASE_PATH', $this->allowed . '/');
        define('EVO_STORAGE_PATH', $this->root . '/outside/');
        $base = $this->file('allowed/sitemap.xml', $this->urlset('https://example.test/base'));
        $storage = $this->file('outside/sitemap.xml', $this->urlset('https://example.test/storage'));
        Context::$directories = [];
        self::assertSame(1, Sitemaper::count($base));
        self::assertSame(1, Sitemaper::count($storage));
        Context::$directories = [$this->allowed];
        self::assertSame(0, Sitemaper::count($storage));
        Context::$directories = false;
        self::assertSame(0, Sitemaper::count($base));
    }

    /**
     * Retain the actual dashboard caller while honoring an explicit narrower policy.
     *
     * Only identity/config and the final view are doubled; the controller performs
     * its existing local metadata checks and production count() uses real fixtures.
     *
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDashboardUsesTheSameDirectoryPolicy(): void
    {
        self::assertFalse(defined('EVO_BASE_PATH'));
        define('EVO_BASE_PATH', $this->allowed . '/');
        $this->file('allowed/sitemap.xml', $this->urlset('https://example.test/page'));
        $before = ManagerContext::$core;
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) =>
            ['check_sMultisite' => false, 'site_name' => 'Fixture'][$key] ?? $default
        );
        ManagerContext::$core = $core;
        try {
            $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['view'])->getMock();
            $controller->method('view')->willReturnCallback(static fn(string $view, array $data): array => $data);
            self::assertSame(1, $controller->dashboard()['sitemaps'][0]['pages']);
            Context::$directories = [$this->root . '/outside'];
            self::assertSame(0, $controller->dashboard()['sitemaps'][0]['pages']);
        } finally {
            ManagerContext::$core = $before;
        }
    }

    /**
     * Keep trusted-directory order/duplicates from changing the policy identity.
     *
     * @since 1.4.0
     */
    public function testPolicyCanonicalizationAndPublishedDefault(): void
    {
        $first = new LocalSitemapPolicy([$this->allowed, $this->root . '/outside']);
        $second = new LocalSitemapPolicy([$this->root . '/outside', $this->allowed, $this->allowed . '/.']);
        self::assertSame($first->fingerprint(), $second->fingerprint());
        self::assertNull($first->resolve('part.xml'));
        $settings = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        self::assertSame([], $settings['sitemap_allowed_directories']);
    }

    /**
     * Enumerate real streaming and fallback parsing without changing PHP extensions.
     *
     * @return array<string, array{bool}>
     * @since 1.4.0
     */
    public static function parsers(): array { return ['XMLReader' => [true], 'fallback' => [false]]; }

    /**
     * Create and track one directory inside the unique disposable fixture tree.
     *
     * @param string $relative Controlled fixture-relative directory.
     * @return string Created directory path.
     * @since 1.4.0
     */
    private function directory(string $relative): string
    {
        $path = $this->root . '/' . $relative;
        mkdir($path);
        $this->directories[] = $path;
        return $path;
    }

    /**
     * Write and track a tiny inert fixture, never an installed or workspace sitemap.
     *
     * @param string $relative Controlled fixture path under the disposable root.
     * @param string $contents XML or tiny gzip data.
     * @return string Created local path.
     * @since 1.4.0
     */
    private function file(string $relative, string $contents): string
    {
        $path = $this->root . '/' . $relative;
        file_put_contents($path, $contents);
        $this->files[] = $path;
        return $path;
    }

    /**
     * Build one namespace-qualified urlset without fetching its page URL.
     *
     * @param string $url Inert page location.
     * @return string Well-formed local sitemap fixture.
     * @since 1.4.0
     */
    private function urlset(string $url): string
    {
        return '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'
            . htmlspecialchars($url, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</loc></url></urlset>';
    }

    /**
     * Build an index with literal filesystem/URI loc values for boundary checks.
     *
     * @param list<string> $locations Inert child references.
     * @return string Well-formed local sitemap index.
     * @since 1.4.0
     */
    private function index(array $locations): string
    {
        return '<sitemapindex>' . implode('', array_map(static fn(string $loc): string =>
            '<sitemap><loc>' . htmlspecialchars($loc, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</loc></sitemap>', $locations)) . '</sitemapindex>';
    }
}
