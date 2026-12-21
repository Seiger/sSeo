<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verify the actual StartSession/Core proxy/CSRF return path after resource SEO save.
 *
 * Child processes use memory-only session storage and resource SQL; the save
 * boundary records a marker instead of bootstrapping any CMS application.
 *
 * @since 1.4.0
 */
class ManagerReturnLifecycleTest extends TestCase
{
    /**
     * A response must unwind middleware, persist once and retain its response cookie.
     *
     * @param string $source Header/session selection fixture.
     * @param string $expected Safe manager Location.
     * @since 1.4.0
     */
    #[DataProvider('sources')]
    public function testRealMiddlewareReturn(string $source, string $expected): void
    {
        $result = $this->runWorker($source);
        self::assertSame(303, $result['status']);
        self::assertSame($expected, $result['location']);
        self::assertSame(['controller', 'after-controller', 'save', 'after-middleware'], $result['events']);
        self::assertSame(1, $result['saves']);
        self::assertSame(1, $result['cookies']);
        self::assertSame('/shop/', $result['cookie_path']);
        self::assertSame(42, $result['saved']);
        self::assertSame('saved', $result['notice']);
        self::assertSame([], $result['flash_new']);
        self::assertSame(['notice'], $result['flash_old']);
        self::assertSame(PHP_SESSION_NONE, $result['native_session_status']);
    }

    /**
     * Exercise accepted session context and refusal of a foreign header after saving.
     *
     * @return array<array{string, string}> Source cases.
     * @since 1.4.0
     */
    public static function sources(): array
    {
        return [['session', '/shop/Backend/index.php?a=27&id=42'], ['external', '/shop/Backend/']];
    }

    /**
     * Global editor flashes and validation input survive the real middleware return.
     *
     * @param string $source Editor/helper or actual validation-error scenario.
     * @param string $editor Expected named GET destination.
     * @since 1.4.0
     */
    #[DataProvider('editorSources')]
    public function testGlobalEditorFlashLifecycle(string $source, string $editor): void
    {
        $result = $this->runWorker($source);
        self::assertSame(303, $result['status']);
        self::assertSame('/shop/sseo/' . $editor, $result['location']);
        self::assertSame($result['core_route_path'], $result['location']);
        self::assertSame(['controller', 'after-controller', 'save', 'after-middleware'], $result['events']);
        self::assertSame(1, $result['saves']);
        self::assertSame(1, $result['cookies']);
        self::assertSame('/shop/', $result['cookie_path']);
        self::assertSame([], $result['flash_new']);
        if ($source === 'templates-conflict') {
            self::assertSame('sSeo::global.templates_conflict', $result['error']);
            self::assertSame(['sseo_settings_draft' => ['templates' => ['sseo_meta_title_document_base' => 'Draft title']]], $result['old_input']);
            self::assertSame('Concurrent title', $result['template_saved']);
            self::assertSame(['_old_input', 'error'], $result['flash_old']);
        } elseif ($source === 'analytics-invalid') {
            self::assertSame('sSeo::global.analytics_invalid_ids', $result['error']);
            self::assertSame('invalid-id', $result['old_input']['sseo_settings_draft']['analytics']['gtm_container_id']);
            self::assertSame(['_old_input', 'error'], $result['flash_old']);
        } else {
            self::assertSame('editor saved', $result['success']);
            self::assertSame(['success'], $result['flash_old']);
        }
        self::assertSame(PHP_SESSION_NONE, $result['native_session_status']);
    }

    /**
     * Exercise each GET route and actual Analytics validation/Templates conflict draft branches.
     *
     * @return array<array{string, string}> Editor lifecycle cases.
     * @since 1.4.0
     */
    public static function editorSources(): array
    {
        return [['editor-templates', 'templates'], ['editor-configure', 'configure'],
            ['editor-analytics', 'analytics'], ['editor-robots', 'robots'], ['editor-llms', 'llms'],
            ['analytics-invalid', 'analytics'], ['templates-conflict', 'templates']];
    }

    /**
     * Execute a memory-only child and fail on any unexpected diagnostics or output.
     *
     * @param string $source Controlled scenario name.
     * @return array Recorded middleware events, flashes, cookies and Location.
     * @since 1.4.0
     */
    private function runWorker(string $source): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1',
            dirname(__DIR__) . '/Fixtures/manager-return-lifecycle-worker.php', $source],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . $output);
        self::assertSame('', $errors);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
