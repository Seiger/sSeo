<?php

namespace Seiger\sSeo\Tests\Unit;

use Carbon\Carbon;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapDate;

/** Check strict source dates without CMS, storage, database or relative clock dependencies. @since 1.4.0 */
class SitemapDateTest extends TestCase
{
    /** Accepted source spellings use deterministic timezone and protocol output. @since 1.4.0 */
    #[DataProvider('validDates')]
    public function testAcceptedDates(mixed $value, string $zone, string $expected): void
    {
        $previous = date_default_timezone_get();
        try { date_default_timezone_set($zone); self::assertSame($expected, SitemapDate::select($value, null)); }
        finally { date_default_timezone_set($previous); }
    }

    /** @return iterable<string,array{mixed,string,string}> Protocol text, SQL dates, Unix seconds and timezone boundaries. @since 1.4.0 */
    public static function validDates(): iterable
    {
        foreach (['0001-01-01', '2024-02-29', '9999-12-31', '2024-02-29T23:59:59Z',
            '2024-02-29T23:59:59.123400+02:00', '2024-02-29T23:59:59+14:00', '2024-02-29T23:59:59-14:00'] as $text) {
            yield $text => [$text, 'Pacific/Honolulu', $text];
        }
        yield 'Unix UTC independent of host' => [1704067200, 'Europe/Kyiv', '2024-01-01T00:00:00+00:00'];
        yield 'Unix text' => ['1704067200', 'Pacific/Honolulu', '2024-01-01T00:00:00+00:00'];
        yield 'first positive Unix second' => [1, 'UTC', '1970-01-01T00:00:01+00:00'];
        yield 'maximum Unix year' => ['253402300799', 'UTC', '9999-12-31T23:59:59+00:00'];
        yield 'SQL winter host zone' => ['2024-01-01 12:34:56', 'Europe/Kyiv', '2024-01-01T12:34:56+02:00'];
        yield 'SQL summer host zone' => ['2024-07-01 12:34:56', 'Europe/Kyiv', '2024-07-01T12:34:56+03:00'];
        yield 'SQL UTC' => ['2024-02-29 00:00:00', 'UTC', '2024-02-29T00:00:00+00:00'];
        yield 'SQL fraction' => ['2024-02-29 12:34:56.123400', 'UTC', '2024-02-29T12:34:56.1234+00:00'];
        yield 'SQL short fraction' => ['2024-02-29 12:34:56.1', 'UTC', '2024-02-29T12:34:56.1+00:00'];
        yield 'SQL zero fraction' => ['2024-02-29 12:34:56.000000', 'UTC', '2024-02-29T12:34:56+00:00'];
        yield 'spring boundary before gap' => ['2024-03-31 02:59:59', 'Europe/Kyiv', '2024-03-31T02:59:59+02:00'];
        yield 'spring boundary after gap' => ['2024-03-31 04:00:00', 'Europe/Kyiv', '2024-03-31T04:00:00+03:00'];
        yield 'fall boundary before repeated hour' => ['2024-10-27 02:59:59', 'Europe/Kyiv', '2024-10-27T02:59:59+03:00'];
        yield 'fall boundary after repeated hour' => ['2024-10-27 04:00:00', 'Europe/Kyiv', '2024-10-27T04:00:00+02:00'];
        yield 'explicit overlap summer' => ['2024-10-27T03:30:00+03:00', 'Europe/Kyiv', '2024-10-27T03:30:00+03:00'];
        yield 'explicit overlap winter' => ['2024-10-27T03:30:00+02:00', 'Europe/Kyiv', '2024-10-27T03:30:00+02:00'];
        yield 'SQL minimum year UTC' => ['0001-01-01 00:00:00', 'UTC', '0001-01-01T00:00:00+00:00'];
    }

    /** Invalid explicit input cannot fall through to a valid but different source date. @since 1.4.0 */
    #[DataProvider('invalidDates')]
    public function testInvalidOverrideOmitsLastmod(mixed $value): void
    {
        self::assertNull(SitemapDate::select($value, '2024-02-29'));
    }

    /** @return iterable<string,array{mixed}> Relative, repaired, unset, malformed and coercible values. @since 1.4.0 */
    public static function invalidDates(): iterable
    {
        foreach ([false, true, 0, '0', -1, '-1', 1704067200.0, INF, NAN, [], ['date' => '2024-02-29'],
            'tomorrow', 'now', '+1 day', 'next monday', '2024-02-30', '2023-02-29', '0000-01-01', '10000-01-01',
            '0000-00-00 00:00:00', '2024-02-30 12:00:00', '2024-02-29 24:00:00', '2024-02-29 23:60:00',
            '2024-02-29 23:59:60', '2024-02-29 1:02:03', '2024-2-29 01:02:03', '2024-02-29 01:02',
            '2024-02-29 01:02:03.1234567', '2024-02-29T01:02:03', '2024-02-29T01:02:03+14:01',
            '2024-02-29T01:02:03-15:00', ' 2024-02-29', '2024-02-29 ', "2024-02-29\n", "2024-02-29\0", "\xff",
            '2024-02-29 01:02:03 UTC', '2024-02-29 01:02:03+02:00', '2024-02-29t01:02:03z',
            '01704067200', '+1704067200', '1704067200junk', '1704067200.1', '1e9', '253402300800',
            '999999999999999999999999999999999999999'] as $index => $value) { yield "invalid $index" => [$value]; }
    }

    /** Null/empty overrides alone permit fallback; missing or invalid fallback never means today. @since 1.4.0 */
    public function testOverrideSelectionAndAbsentFallback(): void
    {
        foreach ([null, ''] as $override) {
            self::assertSame('2024-02-29', SitemapDate::select($override, '2024-02-29'));
            foreach ([null, '', 0, false, [], 'tomorrow'] as $fallback) { self::assertNull(SitemapDate::select($override, $fallback)); }
        }
        self::assertSame('2024-02-29', SitemapDate::select('2024-02-29', 'not a date'));
    }

    /** Local SQL gaps/overlaps are rejected, including partial-hour timezone rollbacks. @since 1.4.0 */
    public function testNaiveSqlDoesNotGuessAcrossTimezoneTransitions(): void
    {
        $previous = date_default_timezone_get();
        try {
            date_default_timezone_set('Europe/Kyiv');
            foreach (['2024-03-31 03:00:00', '2024-03-31 03:59:59', '2024-10-27 03:00:00', '2024-10-27 03:59:59.999999'] as $value) {
                self::assertNull(SitemapDate::select($value, '2024-02-29'));
            }
            date_default_timezone_set('Australia/Lord_Howe');
            self::assertNull(SitemapDate::select('2024-04-07 01:45:00', null));
            self::assertNull(SitemapDate::select('2024-10-06 02:15:00', null));
            date_default_timezone_set('Europe/Kyiv');
            self::assertNull(SitemapDate::select('1900-01-01 12:00:00', null), 'Second-resolution offsets must not be rounded to protocol minutes');
        } finally { date_default_timezone_set($previous); }
    }

    /** Native objects retain instant, timezone and fractions without mutating source values. @since 1.4.0 */
    public function testNativeDateTimeAndCarbonObjects(): void
    {
        foreach ([new DateTime('2024-10-27T03:30:00.123400+02:00'), new DateTimeImmutable('2024-10-27T03:30:00.123400+02:00'),
            Carbon::createFromFormat('!Y-m-d H:i:s.uP', '2024-10-27 03:30:00.123400+02:00')] as $value) {
            $before = $value->format('Y-m-d H:i:s.u e');
            self::assertSame('2024-10-27T03:30:00.1234+02:00', SitemapDate::select($value, null));
            self::assertSame($before, $value->format('Y-m-d H:i:s.u e'));
        }
        self::assertNull(SitemapDate::select((new DateTimeImmutable('2024-01-01T00:00:00Z'))->setDate(10000, 1, 1), null));
        self::assertNull(SitemapDate::select(new DateTimeImmutable('2024-01-01', new DateTimeZone('+15:00')), null));
        $uninitialized = (new \ReflectionClass(DateTime::class))->newInstanceWithoutConstructor();
        self::assertNull(SitemapDate::select($uninitialized, null));
    }

    /** Unexpected values never trigger arbitrary stringification callbacks. @since 1.4.0 */
    public function testObjectsAndResourcesAreNotCoerced(): void
    {
        $object = new class {
            /** Refuse any accidental date-string coercion. @since 1.4.0 */
            public function __toString(): string { throw new \LogicException('Do not coerce source dates'); }
        };
        $stream = fopen('php://memory', 'r+');
        try { foreach ([$object, $stream] as $value) { self::assertNull(SitemapDate::select($value, '2024-02-29')); } }
        finally { fclose($stream); }
    }
}
