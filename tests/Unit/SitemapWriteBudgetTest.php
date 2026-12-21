<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapWriteBudget;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Support\SitemapWriteException;

/** Check strict output budgets without filesystem, CMS or large XML allocations. @since 1.4.0 */
class SitemapWriteBudgetTest extends TestCase
{
    /** Defaults admit exactly the protocol URL ceiling, then reject the next entry. @since 1.4.0 */
    public function testDefaultUrlCeiling(): void
    {
        $budget = new SitemapWriteBudget();
        for ($i = 0; $i < 50000; $i++) { $budget->accept('<url/>'); }
        try { $budget->accept('<url/>'); self::fail('Expected URL ceiling'); }
        catch (SitemapWriteLimitExceeded $exception) {
            self::assertSame('max_urls', $exception->limit);
            self::assertInstanceOf(SitemapWriteException::class, $exception);
        }
    }

    /** Envelope accounting checks the exact byte ceiling without allocating 50 MiB. @since 1.4.0 */
    public function testDefaultByteCeiling(): void
    {
        $budget = new SitemapWriteBudget([], 52428800);
        try { $budget->accept('x'); self::fail('Expected byte ceiling'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        $this->expectException(SitemapWriteLimitExceeded::class);
        new SitemapWriteBudget([], 52428801);
    }

    /** Failed checks do not consume counters and multibyte text is measured in bytes. @since 1.4.0 */
    public function testBoundariesAndRejectedEntryDoNotConsumeBudget(): void
    {
        $budget = new SitemapWriteBudget(['max_urls' => 2, 'max_bytes' => 10], 4);
        try { $budget->accept('1234567'); self::fail('Expected byte rejection'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        $budget->accept('К'); // Two UTF-8 bytes.
        $budget->accept('1234');
        try { $budget->accept(''); self::fail('Expected URL rejection'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_urls', $exception->limit); }
    }

    /** Invalid configuration never disables limits or silently restores defaults. @since 1.4.0 */
    #[DataProvider('invalidLimits')]
    public function testInvalidConfiguration(mixed $configured): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SitemapWriteBudget($configured);
    }

    /** @return iterable<string,array{mixed}> Strict types, ranges and known keys. @since 1.4.0 */
    public static function invalidLimits(): iterable
    {
        foreach ([null, false, true, 0, '', 'limits', (object)[]] as $index => $value) { yield "container $index" => [$value]; }
        foreach (['max_urls' => 50000, 'max_bytes' => 52428800] as $key => $ceiling) {
            foreach ([0, -1, false, true, '1', 1.0, [], (object)[], $ceiling + 1, PHP_INT_MAX, INF, NAN] as $index => $value) {
                yield "$key $index" => [[$key => $value]];
            }
        }
        yield 'unknown' => [['max_depth' => 1]];
        yield 'numeric key' => [[1]];
        yield 'valid and unknown' => [['max_urls' => 1, 'unknown' => 1]];
    }

    /** A caller cannot use negative envelope accounting to obtain extra capacity. @since 1.4.0 */
    public function testNegativeEnvelopeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SitemapWriteBudget([], -1);
    }

    /** Published package defaults remain valid without application/config bootstrap. @since 1.4.0 */
    public function testPublishedDefaultsUseTheProtocolCeilings(): void
    {
        $settings = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        self::assertSame(['max_urls' => 50000, 'max_bytes' => 52428800], $settings['sitemap_write_limits']);
        $budget = new SitemapWriteBudget($settings['sitemap_write_limits']);
        $budget->accept('<url/>');
        self::assertInstanceOf(SitemapWriteBudget::class, $budget);
    }
}
