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
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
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
}
