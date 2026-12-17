<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Tests\Fixtures\ManagerSession\Flash;

require_once dirname(__DIR__) . '/Fixtures/ManagerSession.php';

/**
 * Verify HTML-safe JSON transport in the actual manager flash-message script.
 *
 * Blade uses a namespaced fixture session; no CMS, real session storage, browser,
 * HTTP, or database is initialized. JavaScript display escaping is tested in Node.
 *
 * @since 1.4.0
 */
class ManagerSessionMessageTest extends TestCase
{
    /**
     * Quotes, control characters, and markup must remain one JSON argument.
     *
     * @param string $kind Flash key and notifier method expected from the template.
     * @param string $message Raw flash text supplied by the fixture.
     * @param string $expected Text after invalid UTF-8 substitution, if needed.
     * @since 1.4.0
     */
    #[DataProvider('messages')]
    public function testFlashTextIsSerializedWithoutChangingTheScript(
        string $kind,
        string $message,
        string $expected
    ): void {
        $script = $this->renderScript([$kind => $message]);
        $this->assertSame(
            1,
            preg_match_all('~alertify\.(success|error)\(window\.sSeo\.escapeHtml\((.+)\), 10\);~', $script, $matches)
        );
        $this->assertSame($kind, $matches[1][0]);
        $this->assertSame($expected, json_decode($matches[2][0], true, 512, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('<', $matches[2][0]);
        $this->assertStringNotContainsString('>', $matches[2][0]);
        $this->assertSame([], Flash::$messages);
    }

    /**
     * Exercise both flash kinds and HTML/JavaScript boundary characters.
     *
     * @return iterable<string, array{string, string, string}>
     * @since 1.4.0
     */
    public static function messages(): iterable
    {
        $values = [
            'ordinary text' => 'Data successfully updated!',
            'quotes and backslash' => '"quoted" \'single\' \\ending\\',
            'control characters' => "line\r\nnext\tpart",
            'script boundary' => '</script><div id="sseo-escaped-outside">marker</div><script>',
            'markup' => '<b title="value">literal & text</b>',
            'entities' => '&lt;tag&gt; &amp; &#39;',
            'unicode' => 'Невалідні Analytics ID: Київ 🦅',
            'line separators' => "first\u{2028}second\u{2029}third",
            'template syntax' => '{{chunk}} [*pagetitle*] $& $$ :uri',
            'invalid UTF-8' => "invalid\xFF",
        ];

        foreach (['success', 'error'] as $kind) {
            foreach ($values as $name => $value) {
                yield "$kind/$name" => [$kind, $value, $name === 'invalid UTF-8' ? "invalid\u{FFFD}" : $value];
            }
        }
    }

    /**
     * Keep both message kinds independent when they appear in the same response.
     *
     * @since 1.4.0
     */
    public function testBothFlashMessagesKeepTheirNotifierAndDelay(): void
    {
        $script = $this->renderScript(['success' => 'Saved', 'error' => 'Error']);
        $this->assertSame(
            2,
            preg_match_all('~alertify\.(success|error)\(window\.sSeo\.escapeHtml\((.+)\), 10\);~', $script, $matches)
        );
        $this->assertSame(['success', 'error'], $matches[1]);
        $this->assertSame(['Saved', 'Error'], array_map(
            static fn (string $json): string => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            $matches[2]
        ));
    }

    /**
     * A response without truthy flash text must not emit a notification.
     *
     * @since 1.4.0
     */
    public function testMissingAndEmptyFlashMessagesRemainSilent(): void
    {
        $this->assertStringNotContainsString('alertify.', $this->renderScript([]));
        $this->assertStringNotContainsString('alertify.', $this->renderScript(['success' => '', 'error' => '']));
    }

    /**
     * Render only the production notification script through a fixture session.
     *
     * SSEO_SESSION_MESSAGE_VIEW selects a trusted historical template for the
     * negative-control run; the default always reads the current checkout.
     *
     * @param array<string, string> $messages Flash text supplied to Blade.
     * @return string HTML5 script text after verifying DOM containment.
     * @since 1.4.0
     */
    private function renderScript(array $messages): string
    {
        $path = getenv('SSEO_SESSION_MESSAGE_VIEW') ?: dirname(__DIR__, 2) . '/views/index.blade.php';
        $source = file_get_contents($path);
        $this->assertSame(
            1,
            preg_match('~<script>\s*document\.addEventListener\("DOMContentLoaded".*?</script>~s', $source, $match)
        );
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiled = $compiler->compileString($match[0]);
        Flash::$messages = $messages;
        $level = ob_get_level();
        ob_start();

        try {
            eval('namespace Seiger\sSeo\Tests\Fixtures\ManagerSession; ?>' . $compiled);
            $html = (string)ob_get_contents();
        } finally {
            Flash::$messages = [];
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $document = HTMLDocument::createFromString(
            '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR
        );
        $this->assertSame(1, $document->getElementsByTagName('script')->length);
        $this->assertNull($document->getElementById('sseo-escaped-outside'));

        return $document->getElementsByTagName('script')->item(0)->textContent;
    }
}
