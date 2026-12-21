<?php

namespace Seiger\sSeo\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DateObjectError;

/**
 * Convert known resource date shapes without relative parsing or calendar repair.
 *
 * Raw model attributes avoid Eloquent's permissive date casts before validation.
 * Unix timestamps are UTC; naive SQL timestamps retain the host PHP timezone.
 * A bad explicit override is omitted rather than replaced with a different date.
 *
 * @since 1.4.0
 */
final class SitemapDate
{
    /**
     * Select the explicit SEO modification date, falling back only when absent.
     *
     * Positive canonical Unix seconds, real protocol dates/timestamps, exact SQL
     * timestamps and native DateTime/Carbon objects are supported. Null, empty,
     * zero/unset Unix values, unsupported types and invalid dates return null.
     * No current-time fallback, object stringification or source mutation occurs.
     *
     * @param mixed $override Raw joined SEO last_modified attribute.
     * @param mixed $fallback Raw editedon or updated_at attribute.
     * @return string|null Valid lastmod text, or omission with the URL retained.
     * @since 1.4.0
     */
    public static function select(mixed $override, mixed $fallback): ?string
    {
        $value = $override === null || $override === '' ? $fallback : $override;
        if ($value instanceof DateTimeInterface) {
            try { return self::format(DateTimeImmutable::createFromInterface($value)); }
            catch (DateObjectError) { return null; }
        }
        if (is_int($value)) { $value = (string)$value; }
        if (!is_string($value)) { return null; }
        if (preg_match('/\A[1-9][0-9]{0,11}\z/', $value)) {
            if (strlen($value) === 12 && strcmp($value, '253402300799') > 0) { return null; }
            return self::format(new DateTimeImmutable('@' . $value));
        }
        $protocol = SitemapXml::lastmod($value);
        if ($protocol !== null) { return $protocol; }
        if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?\z/', $value)
            || SitemapXml::lastmod(str_replace(' ', 'T', $value) . 'Z') === null) { return null; }
        $format = str_contains($value, '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone(date_default_timezone_get()));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $date->format('Y-m-d H:i:s') !== substr($value, 0, 19) || self::ambiguous($date)) { return null; }
        return self::format($date);
    }

    /**
     * Reject repeated local SQL wall times instead of guessing one side of a timezone rollback.
     *
     * Explicit-offset text and native instants bypass this naive-SQL-only check.
     *
     * @param DateTimeImmutable $date Strictly parsed local SQL timestamp.
     * @return bool Whether multiple instants share that local wall time.
     * @since 1.4.0
     */
    private static function ambiguous(DateTimeImmutable $date): bool
    {
        $instant = $date->getTimestamp();
        $transitions = $date->getTimezone()->getTransitions($instant - 172800, $instant + 172800);
        if ($transitions === false) { return false; }
        $wall = $instant + $date->getOffset();
        $previous = $transitions[0]['offset'];
        foreach (array_slice($transitions, 1) as $transition) {
            $offset = $transition['offset'];
            if ($previous > $offset && $wall >= $transition['ts'] + $offset && $wall < $transition['ts'] + $previous) {
                return true;
            }
            $previous = $offset;
        }
        return false;
    }

    /**
     * Emit a protocol timestamp without mutating native objects or rounding timezone seconds.
     *
     * @param DateTimeImmutable $date Native validated instant with its own timezone.
     * @return string|null Timestamp within protocol year/offset bounds.
     * @since 1.4.0
     */
    private static function format(DateTimeImmutable $date): ?string
    {
        if ($date->getOffset() % 60 !== 0) { return null; }
        $fraction = rtrim($date->format('u'), '0');
        $value = $date->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . $date->format('P');
        return SitemapXml::lastmod($value);
    }
}
