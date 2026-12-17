<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keep stored redirect values in HTML data attributes, outside handler source.
 *
 * Compiles the production button with real Blade and inspects HTML5 attributes
 * without a manager session, browser execution, CMS bootstrap, or database.
 *
 * @since 1.4.0
 */
class RedirectDeleteButtonTest extends TestCase
{
    /**
     * Quotes, markup, and escape syntax must not change the click handler or DOM.
     *
     * @param string $uri Inert stored URI to render as button data.
     * @since 1.4.0
     */
    #[DataProvider('storedUris')]
    public function testStoredUriIsDataRatherThanHandlerSource(string $uri): void
    {
        $path = getenv('SSEO_REDIRECT_ROW_VIEW')
            ?: dirname(__DIR__, 2) . '/views/partials/redirects/tableRow.blade.php';
        $source = file_get_contents($path);
        $this->assertSame(1, preg_match_all('~<button\b[^>]*>.*?</button>~s', $source, $matches));
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiled = $compiler->compileString($matches[0][0]);
        $item = (object)['id' => 42, 'old_url' => $uri];
        $level = ob_get_level();
        ob_start();

        try {
            eval('?>' . $compiled);
            $html = (string)ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        $document = HTMLDocument::createFromString(
            '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_NOERROR
        );
        $buttons = $document->getElementsByTagName('button');
        $this->assertSame(1, $buttons->length);
        $button = $buttons->item(0);
        $this->assertSame(
            'deleteRedirect(this.dataset.redirectId, this.dataset.redirectUri);',
            $button->getAttribute('onclick')
        );
        $this->assertSame('42', $button->getAttribute('data-redirect-id'));
        $this->assertSame($uri, $button->getAttribute('data-redirect-uri'));
        $this->assertSame('button', $button->getAttribute('type'));
        $this->assertFalse($button->hasAttribute('onmouseover'));
        $this->assertNull($document->getElementById('sseo-escaped-outside'));
    }

    /**
     * Exercise HTML attribute, JavaScript string, and literal entity boundaries.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function storedUris(): array
    {
        return [
            'plain' => ['old-page'],
            'empty' => [''],
            'apostrophe' => ["o'reilly"],
            'double quote' => ['page-"quoted"'],
            'attribute syntax' => ['" onmouseover="marker'],
            'backslash' => ['path\\ending\\'],
            'markup' => ['</button><div id="sseo-escaped-outside">marker</div>'],
            'literal entities' => ['&quot; &lt;tag&gt; &#39; &amp;'],
            'replacement tokens' => ['/$&/$$/:uri'],
            'unicode' => ['Україна/Київ/їжак🦅'],
            'line breaks' => ["line\nnext\tpart"],
            'script-like text' => ['</script><script type="text/plain">marker</script>'],
        ];
    }
}
