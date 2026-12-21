<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use function Seiger\sSeo\Tests\Fixtures\ManagerTextarea\evo as fixtureSettings;

require_once dirname(__DIR__) . '/Fixtures/ManagerTextarea.php';

/**
 * Render production textarea fragments and inspect their browser HTML5 structure.
 *
 * Uses real Blade escaping, fixture settings, and temporary text files, without
 * a CMS bootstrap, manager session, HTTP requests, or database queries.
 *
 * @since 1.4.0
 */
class ManagerTextareaEscapingTest extends TestCase
{
    private static string $directory;
    private const FILES = ['robots.txt', 'llms.txt', 'sample-robots.txt'];

    /**
     * Allocate an owned file tree and a namespaced base path for render fixtures.
     *
     * @since 1.4.0
     */
    public static function setUpBeforeClass(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sseo-textarea-');
        if ($path === false || !unlink($path) || !mkdir($path)) {
            throw new RuntimeException('Cannot create the textarea fixture directory.');
        }

        self::$directory = $path;
        define('Seiger\sSeo\Tests\Fixtures\ManagerTextarea\EVO_BASE_PATH', $path . '/');
    }

    /**
     * Start each render with no files or previously configured settings.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        fixtureSettings()->values = [];
        foreach (self::FILES as $file) {
            if (is_file(self::$directory . '/' . $file)) {
                unlink(self::$directory . '/' . $file);
            }
        }
    }

    /**
     * Remove only the files and directory allocated by this fixture.
     *
     * @since 1.4.0
     */
    public static function tearDownAfterClass(): void
    {
        fixtureSettings()->values = [];
        foreach (self::FILES as $file) {
            if (is_file(self::$directory . '/' . $file)) {
                unlink(self::$directory . '/' . $file);
            }
        }
        rmdir(self::$directory);
    }

    /**
     * Keep root and multisite editor contents inside the intended textarea.
     *
     * @param string $editor robots or llms editor.
     * @param string $key Root or site-specific form field name.
     * @param string $content Inert file content to display literally.
     * @since 1.4.0
     */
    #[DataProvider('fileEditors')]
    public function testFileContentsStayInTheirTextarea(string $editor, string $key, string $content): void
    {
        $path = self::$directory . '/' . $editor . '.txt';
        file_put_contents($path, $content);
        file_put_contents(self::$directory . '/sample-robots.txt', 'unselected fallback');
        $before = hash_file('sha256', $path);
        $html = $this->renderTextarea(
            $editor . 'Tab.blade.php',
            0,
            ['key' => $key, $editor === 'robots' ? 'robot' : 'llm' => $path]
        );

        $this->assertTextarea($html, $key, $content);
        $this->assertSame($before, hash_file('sha256', $path));
    }

    /**
     * Include root and site-specific field names for each file editor.
     *
     * @return iterable<string, array{string, string, string}>
     * @since 1.4.0
     */
    public static function fileEditors(): iterable
    {
        foreach (['robots', 'llms'] as $editor) {
            foreach ([$editor, 'shop_' . $editor] as $key) {
                foreach (self::contents() as $name => $content) {
                    yield "$key/$name" => [$editor, $key, $content];
                }
            }
        }
    }

    /**
     * Escape the robots sample fallback just like a selected robots file.
     *
     * @param string $content Literal content of the sample file.
     * @since 1.4.0
     */
    #[DataProvider('sampleContents')]
    public function testRobotsSampleFallbackIsEscaped(string $content): void
    {
        $path = self::$directory . '/sample-robots.txt';
        file_put_contents($path, $content);
        $html = $this->renderTextarea('robotsTab.blade.php', 0, ['key' => 'robots', 'robot' => '']);

        $this->assertTextarea($html, 'robots', $content);
        $this->assertSame($content, file_get_contents($path));
    }

    /**
     * Supply the same boundary cases for the sample-file branch.
     *
     * @return iterable<string, array{string}>
     * @since 1.4.0
     */
    public static function sampleContents(): iterable
    {
        foreach (self::contents() as $name => $content) {
            yield $name => [$content];
        }
    }

    /**
     * Preserve empty editor values when neither a file nor a fallback exists.
     *
     * @since 1.4.0
     */
    public function testMissingFilesGiveEmptyTextareas(): void
    {
        $this->assertTextarea(
            $this->renderTextarea('robotsTab.blade.php', 0, ['key' => 'robots', 'robot' => '']),
            'robots',
            ''
        );
        $this->assertTextarea(
            $this->renderTextarea('llmsTab.blade.php', 0, ['key' => 'llms', 'llm' => '']),
            'llms',
            ''
        );
    }

    /**
     * Escape all nine meta settings while preserving languages and template syntax.
     *
     * @param int $index Textarea position in the production template.
     * @param string $key Setting and form field name.
     * @param string $lang Editor language used by the production expression.
     * @param string $content Literal template value.
     * @since 1.4.0
     */
    #[DataProvider('metaEditors')]
    public function testMetaTemplatesStayLiteral(int $index, string $key, string $lang, string $content): void
    {
        fixtureSettings()->values = [$key => $content];
        $html = $this->renderTextarea('templatesTab.blade.php', $index, ['lang' => $lang]);

        $this->assertTextarea($html, $key, $content);
        $this->assertSame([$key => $content], fixtureSettings()->values);
    }

    /**
     * Cover the production order of document, category, and product meta fields.
     *
     * @return iterable<string, array{int, string, string, string}>
     * @since 1.4.0
     */
    public static function metaEditors(): iterable
    {
        $index = 0;
        foreach (['document', 'prodcat', 'product'] as $type) {
            foreach (['title', 'description', 'keywords'] as $field) {
                foreach (['base', 'uk'] as $lang) {
                    $key = "sseo_meta_{$field}_{$type}_{$lang}";
                    foreach (self::contents() as $name => $content) {
                        yield "$key/$name" => [$index, $key, $lang, $content];
                    }
                }
                $index++;
            }
        }
    }

    /**
     * Supply inert markup boundaries and text whose literal representation matters.
     *
     * @return array<string, string>
     * @since 1.4.0
     */
    private static function contents(): array
    {
        return [
            'empty string' => '',
            'plain lines' => "User-agent: *\nAllow: /",
            'closing tag' => '</textarea><div id="sseo-escaped-outside">marker</div><textarea>',
            'mixed-case closing tag' => '</TeXtArEa><div id="sseo-escaped-outside">marker</div><textarea>',
            'literal entities' => '&lt;/textarea&gt; &amp; &#60; &#x3c;',
            'quotes and markup' => '<tag a="quoted">\'single\' & "double"</tag>',
            'leading newline' => "\nUser-agent: *\nAllow: /",
            'unicode' => 'Україна — Київ, Львів та їжак 🦅',
            'template syntax' => '[*pagetitle*] [(site_name)] [[Snippet? &key=literal]] {{chunk}} <?php literal ?>',
            'CRLF' => "User-agent: *\r\nAllow: /\r\n",
        ];
    }

    /**
     * Compile the actual textarea boundary without rendering the manager layout.
     *
     * Only trusted repository template code is evaluated. Settings and file data
     * stay runtime values, with evo() and EVO_BASE_PATH resolved in the fixture namespace.
     * SSEO_TEXTAREA_VIEWS selects a trusted historical snapshot for the baseline check.
     *
     * @param string $file Production Blade filename.
     * @param int $index Textarea position to render.
     * @param array<string, string> $data Variables used by the selected fragment.
     * @return string Rendered HTML for one production textarea.
     * @since 1.4.0
     */
    private function renderTextarea(string $file, int $index, array $data): string
    {
        $root = getenv('SSEO_TEXTAREA_VIEWS') ?: dirname(__DIR__, 2) . '/views';
        $source = file_get_contents($root . '/' . $file);
        preg_match_all('~<textarea\b[^>]*>.*?</textarea>~s', $source, $matches);
        $this->assertCount($file === 'templatesTab.blade.php' ? 9 : 1, $matches[0]);

        $compiler = new BladeCompiler(new Filesystem(), self::$directory);
        $compiled = $compiler->compileString($matches[0][$index]);
        if ($file !== 'templatesTab.blade.php') {
            $kind = $file === 'robotsTab.blade.php' ? 'robots' : 'llms';
            $snapshot = (new \Seiger\sSeo\Support\SeoTextFileWriter())->snapshot(self::$directory, $kind . '.txt');
            $snapshot['input'] = $snapshot['content'];
            $data['fileSnapshots'] = [$data['key'] => $snapshot];
        }
        if ($file === 'templatesTab.blade.php') { $data['settingsForm'] = ['input' => fixtureSettings()->values]; }
        extract($data, EXTR_SKIP);
        $level = ob_get_level();
        ob_start();

        try {
            eval('namespace Seiger\sSeo\Tests\Fixtures\ManagerTextarea; ?>' . $compiled);
            return (string)ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Verify HTML5 RCDATA containment and the editor's browser-normalized value.
     *
     * The extra leading LF in the production templates is consumed by HTML's
     * textarea rule, preserving an LF that belongs to the stored text itself.
     *
     * @param string $html Rendered textarea fragment.
     * @param string $name Expected form field name.
     * @param string $expected Original text; HTML normalizes CRLF/CR to LF.
     * @since 1.4.0
     */
    private function assertTextarea(string $html, string $name, string $expected): void
    {
        $document = HTMLDocument::createFromString(
            '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR
        );
        $textareas = $document->getElementsByTagName('textarea');
        $this->assertSame(1, $textareas->length);
        $this->assertNull($document->getElementById('sseo-escaped-outside'));
        $this->assertSame($name, $textareas->item(0)->getAttribute('name'));
        $this->assertSame(str_replace(["\r\n", "\r"], "\n", $expected), $textareas->item(0)->textContent);
    }
}
