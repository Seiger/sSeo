<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\FrontendRedirect;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpFoundation\Response;
use ReflectionClass;

/**
 * Verify exact delegation and native Core/session/classic/worker behavior offline.
 *
 * Child processes execute actual supported Core::sendRedirect and EvoSessionProxy,
 * replacing only header transport and rejected-target rendering. No CMS boot,
 * HTTP server, native session file, site database or network access is needed.
 *
 * @since 1.4.0
 */
class FrontendRedirectTest extends TestCase
{
    /**
     * Delegate once with unchanged bytes/status and only the necessary external-host opt-in.
     *
     * @param string $target Stored/canonical target.
     * @param int $status Existing rule status.
     * @param bool $external Expected core guard mode.
     * @since 1.4.0
     */
    #[DataProvider('targets')]
    public function testExactCoreDelegation(string $target, int $status, bool $external): void
    {
        $core = $this->createMock(Core::class);
        $core->expects(self::once())->method('sendRedirect')->with($target, 0, 'REDIRECT_HEADER', $status, $external)->willReturn(false);
        FrontendRedirect::send($core, $target, $status, 'http://example.test/shop/');
    }

    /**
     * Keep native host semantics separate from core target validation and product policy.
     *
     * @return array<string, array{string, int, bool}>
     * @since 1.4.0
     */
    public static function targets(): array
    {
        return [
            'relative' => ['/Destination?x=1&x=2', 301, false], 'plain relative' => ['Destination', 302, false],
            'HTTPS same host' => ['https://example.test/AbC?token=X%2F+Y', 307, false],
            'case-insensitive host' => ['http://EXAMPLE.TEST:8080/AbC', 301, false],
            'WWW' => ['https://www.example.test/AbC', 301, true],
            'stored external' => ['https://partner.test/Offer', 302, true],
            'protocol relative external remains core decision' => ['//partner.test/Offer', 307, true],
            'invalid scheme remains core decision' => ['javascript:alert(0)', 301, false],
            'empty remains core decision' => ['', 301, false],
        ];
    }

    /**
     * A response returned from this event is collected, not dispatched through router output.
     *
     * This calls actual Core::invokeEvent with only its event container initialized,
     * proving why returning a Response from early OnLoadSettings is insufficient.
     *
     * @since 1.4.0
     */
    public function testEarlyEventCollectsResponsesWithoutSendingThem(): void
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $events = new Dispatcher();
        $core->instance('events', $events);
        $response = $this->createMock(Response::class);
        $response->expects(self::never())->method('send');
        $events->listen('evolution.OnLoadSettings', static fn() => $response);
        self::assertSame([$response], $core->invokeEvent('OnLoadSettings', ['config' => []]));
    }

    /**
     * Early response exceptions bubble out of event dispatch instead of being sent there.
     *
     * The router response catch belongs to the later processRoutes call; event
     * dispatch does not turn this exception into a completed bootstrap redirect.
     *
     * @since 1.4.0
     */
    public function testEarlyEventDoesNotCatchResponseExceptions(): void
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $events = new Dispatcher();
        $core->instance('events', $events);
        $exception = new HttpResponseException(new Response());
        $events->listen('evolution.OnLoadSettings', static fn() => throw $exception);
        $this->expectExceptionObject($exception);
        $core->invokeEvent('OnLoadSettings');
    }

    /**
     * Run actual plugin listeners and native core sendRedirect through terminal CLI workers.
     *
     * Session writes must precede every redirect header and happen only once,
     * including after native shutdown/worker cleanup. The emitted target/status
     * remain exact and neither later event listeners nor parser rendering resumes.
     *
     * @param string $scenario Actual listener path.
     * @param string $target Request target or saved redirect destination.
     * @param int $status Canonical WWW mode or stored response code.
     * @param bool $session Whether a real session proxy/store is initialized.
     * @param bool $worker Request the core's worker termination mode if available.
     * @param string $expected Exact Location target.
     * @param int $expectedStatus Exact emitted response status.
     * @since 1.4.0
     */
    #[DataProvider('lifecycleCases')]
    public function testNativeLifecycle(string $scenario, string $target, int $status, bool $session, bool $worker, string $expected, int $expectedStatus): void
    {
        $result = $this->runWorker($scenario, $target, $status, $session, $worker);
        self::assertFalse($result['continued']);
        self::assertFalse($result['later_listener']);
        self::assertFalse($result['rejected']);
        self::assertSame([], $result['native_headers'], 'The plugin must not send its own headers.');
        $events = $result['events'];
        if ($session) { self::assertSame(['save'], array_shift($events)); }
        self::assertSame([['header', 'HTTP/1.1 ' . $expectedStatus . ' ' . [301 => 'Moved Permanently', 302 => 'Found', 307 => 'Temporary Redirect'][$expectedStatus]],
            ['header', 'Location: ' . $expected]], $events);
        self::assertSame($session ? 1 : 0, $result['saves']);
        self::assertSame([[$session ? 1 : 0, $session], [$session ? 1 : 0, $session]], $result['at_headers']);
        if ($session) {
            self::assertSame('preserved', $result['payload']['native.marker']);
            self::assertSame('preserved', $result['payload']['laravel_marker']);
            self::assertSame('saved', $result['payload']['notice']);
            self::assertSame(['notice'], $result['payload']['_flash']['old']);
        }
        self::assertSame($result['worker'], $result['worker_survived']);
        self::assertSame($result['worker'], $result['worker_cleaned']);
        self::assertSame($result['worker'], $result['worker_next_request']);
        if ($scenario === 'stored') {
            self::assertSame(base64_encode($target), $result['stored_target']);
            self::assertSame(1, $result['stored_count']);
        }
    }

    /**
     * Cover early/404, HTTP statuses, no-session and request-scoped worker termination.
     *
     * @return iterable<string, array{string, string, int, bool, bool, string, int}>
     * @since 1.4.0
     */
    public static function lifecycleCases(): iterable
    {
        yield 'early canonical' => ['canonical', '/shop/Page?x=AbC&x=2', 0, true, false, 'http://example.test/shop/Page.html?x=AbC&x=2', 301];
        yield 'early WWW opaque query' => ['canonical', '/shop/payment-callback/AbC?x=Ab%2F+Y', 2, true, false, 'http://www.example.test/shop/payment-callback/AbC?x=Ab%2F+Y', 301];
        yield 'same-host encoded query' => ['canonical', '/shop/Page?x=%0d%0aLocation%3Atest', 0, true, false, 'http://example.test/shop/Page.html?x=%0d%0aLocation%3Atest', 301];
        yield 'sessions disabled' => ['canonical', '/shop/Page', 0, false, false, 'http://example.test/shop/Page.html', 301];
        yield 'stored sessions disabled' => ['stored', '/Destination', 302, false, false, '/Destination', 302];
        yield 'stored same-host opaque data' => ['stored', 'https://EXAMPLE.TEST/AbC?x=%250d&x=Ab%2F+Y', 307, true, false, 'https://EXAMPLE.TEST/AbC?x=%250d&x=Ab%2F+Y', 307];
        yield 'stored external fragment' => ['stored', 'https://Partner.TEST/Offer?x=Ab%2f+Y&x=2#Section', 301, true, false, 'https://Partner.TEST/Offer?x=Ab%2f+Y&x=2#Section', 301];
        yield 'stored outer spaces' => ['stored', ' https://partner.test/Offer ', 302, true, false, 'https://partner.test/Offer', 302];
        yield 'stored relative unicode' => ['stored', '/Київ?Page=2#Part', 307, true, false, '/Київ?Page=2#Part', 307];
        foreach ([301, 302, 307] as $status) {
            yield 'stored relative ' . $status => ['stored', '/Destination?x=1&x=2', $status, true, false, '/Destination?x=1&x=2', $status];
            yield 'stored external ' . $status => ['stored', 'https://partner.test/Offer?code=Ab%2F+X', $status, true, false, 'https://partner.test/Offer?code=Ab%2F+X', $status];
        }
        yield 'canonical worker' => ['canonical', '/shop/Page', 0, true, true, 'http://example.test/shop/Page.html', 301];
        yield 'stored worker' => ['stored', 'https://partner.test/Offer', 307, true, true, 'https://partner.test/Offer', 307];
    }

    /**
     * Direct Core target rejections remain terminal, independently of stored-rule policy.
     *
     * @param string $target Invalid stored target.
     * @since 1.4.0
     */
    #[DataProvider('rejectedTargets')]
    public function testNativeCoreGuardsRemainInEffect(string $target): void
    {
        $result = $this->runWorker('direct', $target, 302, true, false);
        self::assertTrue($result['rejected']);
        self::assertFalse($result['continued']);
        self::assertSame([], $result['at_headers']);
        self::assertSame([], $result['native_headers']);
    }

    /**
     * Supply inert invalid schemes/authority/header boundaries, never followed as URLs.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function rejectedTargets(): array
    {
        return ['scheme' => ['javascript:alert(0)'], 'protocol relative' => ['//partner.test/Offer'],
            'raw newline' => ["/Destination\r\nX: marker"], 'external encoded control' => ['https://partner.test/Offer?x=%0d']];
    }

    /**
     * Invalid legacy rules must continue 404 handling without emission or database repair.
     *
     * @param string $target Existing raw field.
     * @param int $status Existing status, including unsupported legacy codes.
     * @param bool $worker Whether supported request-scoped worker cleanup is active.
     * @since 1.4.0
     */
    #[DataProvider('invalidLegacyRules')]
    public function testInvalidLegacyRuleContinues(string $target, int $status, bool $worker): void
    {
        $result = $this->runWorker('stored', $target, $status, true, $worker);
        self::assertFalse($result['rejected']);
        self::assertTrue($result['continued']);
        self::assertTrue($result['later_listener']);
        self::assertSame([], $result['at_headers']);
        self::assertSame([], $result['native_headers']);
        self::assertSame(base64_encode($target), $result['stored_target']);
        self::assertSame(1, $result['stored_count']);
    }

    /**
     * Do not repair malformed values, reinterpret unsafe references or substitute a status.
     *
     * @return iterable<string, array{string, int, bool}> Legacy invalid rules.
     * @since 1.4.0
     */
    public static function invalidLegacyRules(): iterable
    {
        foreach (['javascript:marker', '//partner.test/Offer', '/\\partner.test/Offer',
            'https://user@partner.test/Offer', 'https://partner.test/Offer?x=%0d',
            'https://EXAMPLE.TEST/AbC?x=%0d&x=Ab%2F+Y', '/Target?x=%00',
            '/bad%', "\n/Target", "invalid\xff", '', ' '] as $index => $target) {
            foreach ([false, true] as $worker) {
                yield "target-$index/" . (int)$worker => [$target, 302, $worker];
            }
        }
        foreach ([0, 303, 308, 999] as $status) {
            yield "status-$status" => ['https://partner.test/Offer', $status, false];
        }
    }

    /**
     * Skipping a bad rule retains actual robots/llms and index/immutable-part file responses.
     *
     * @param string $name Owned file to serve after skipping the invalid rule.
     * @since 1.4.0
     */
    #[DataProvider('fileFallbacks')]
    public function testInvalidLegacyRuleAllowsFileResponse(string $name): void
    {
        $result = $this->runWorker('file-' . $name, 'javascript:marker', 302, false, false);
        self::assertFalse($result['rejected']);
        self::assertSame([], $result['at_headers']);
        self::assertSame(['Content-Type: ' . (in_array($name, ['sitemap', 'part'], true) ? 'text/xml' : 'text/plain')], $result['native_headers']);
        $filename = $name === 'part' ? 'sitemap-' . str_repeat('a', 32) . '-1.xml' : $name . ($name === 'sitemap' ? '.xml' : '.txt');
        self::assertSame('fixture ' . $filename, $result['file_output']);
        self::assertTrue($result['file_unchanged']);
        self::assertSame(base64_encode('javascript:marker'), $result['stored_target']);
        self::assertSame(1, $result['stored_count']);
    }

    /**
     * Cover text files and both sitemap response branches without starting an HTTP server.
     *
     * @return array<array{string}> File response names.
     * @since 1.4.0
     */
    public static function fileFallbacks(): array { return [['robots'], ['llms'], ['sitemap'], ['part']]; }

    /**
     * Trusted WWW origins do not bypass the core's stricter external URL guard.
     *
     * @since 1.4.0
     */
    public function testCanonicalWwwStillHonorsTheCoreExternalGuard(): void
    {
        $result = $this->runWorker('canonical', '/shop/payment-callback/AbC?x=%0d', 2, true, false);
        self::assertTrue($result['rejected']);
        self::assertSame([], $result['at_headers']);
        self::assertFalse($result['later_listener']);
    }

    /**
     * Disabled or unmatched stored rules leave normal not-found handling to the CMS.
     *
     * @param string $scenario Disabled feature or absent matching rule.
     * @since 1.4.0
     */
    #[DataProvider('nonRedirects')]
    public function testNotFoundWithoutRedirectContinues(string $scenario): void
    {
        $result = $this->runWorker($scenario, '/Destination', 301, false, false);
        self::assertTrue($result['continued']);
        self::assertTrue($result['later_listener']);
        self::assertSame([], $result['at_headers']);
        self::assertSame([], $result['native_headers']);
    }

    /**
     * Keep feature and record selection bypasses independent.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function nonRedirects(): array { return ['disabled' => ['disabled'], 'no match' => ['nomatch']]; }

    /**
     * Execute one network-free native lifecycle and reject unexpected PHP diagnostics/output.
     *
     * @param string $scenario Listener to dispatch.
     * @param string $target Input URI or saved destination.
     * @param int $status Existing rule code/canonical WWW flag.
     * @param bool $session Initialize the actual proxy/store.
     * @param bool $worker Request supported native worker cleanup.
     * @return array Native events and persisted session payload.
     * @since 1.4.0
     */
    private function runWorker(string $scenario, string $target, int $status, bool $session, bool $worker): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/redirect-lifecycle-worker.php',
            $scenario, $target, (string)$status, $session ? '1' : '0', $worker ? '1' : '0'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . $output);
        self::assertSame('', $errors);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
