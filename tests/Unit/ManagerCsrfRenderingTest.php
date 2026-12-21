<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use EvolutionCMS\Core;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Render the actual form directives and meta tag using the core's token helpers.
 *
 * Children isolate global helper declarations and native session fixtures. No
 * session handler, CMS bootstrap, live request or database is used.
 *
 * @since 1.4.0
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ManagerCsrfRenderingTest extends TestCase
{
    /**
     * Every write form and AJAX page must expose the same current session token.
     *
     * @param string $view Production form template.
     * @since 1.4.0
     */
    #[DataProvider('forms')]
    public function testFormAndAjaxTokenAgree(string $view): void
    {
        $root = dirname(__DIR__, 2);
        $core = dirname((new ReflectionClass(Core::class))->getFileName(), 2);
        require_once $core . '/functions/laravel.php';
        $_SESSION = ['mgrValidated' => true, '_token' => 'fixture-current-token'];
        $source = file_get_contents($root . '/views/' . $view . 'Tab.blade.php');
        self::assertSame(1, preg_match('~<form\b[^>]*>\s*@csrf~', $source, $form));
        self::assertSame(1, preg_match('~<meta name="csrf-token"[^>]+>~', file_get_contents($root . '/views/index.blade.php'), $meta));
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $level = ob_get_level();
        ob_start();
        try {
            // Compile only the actual credential fragments; route/view services stay inert.
            $fragment = '<!doctype html><html><head>' . $meta[0] . '</head><body>' . substr($form[0], -5) . '</body></html>';
            eval('?>' . $compiler->compileString($fragment));
            $html = (string)ob_get_contents();
        } finally {
            while (ob_get_level() > $level) { ob_end_clean(); }
        }
        $document = HTMLDocument::createFromString($html);
        self::assertSame('fixture-current-token', $document->getElementsByTagName('meta')->item(0)->getAttribute('content'));
        self::assertSame(1, $document->getElementsByTagName('input')->length);
        $input = $document->getElementsByTagName('input')->item(0);
        self::assertSame('hidden', $input->getAttribute('type'));
        self::assertSame('_token', $input->getAttribute('name'));
        self::assertSame('fixture-current-token', $input->getAttribute('value'));
        self::assertSame('fixture-current-token', $_SESSION['_token']);
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    /**
     * Include global configuration, analytics, templates, files and resource SEO.
     *
     * @return array<string, array{string}> Production form names.
     * @since 1.4.0
     */
    public static function forms(): array
    {
        return array_combine(['configure', 'analytics', 'templates', 'robots', 'llms', 'module'],
            array_map(static fn ($name) => [$name], ['configure', 'analytics', 'templates', 'robots', 'llms', 'module']));
    }
}
