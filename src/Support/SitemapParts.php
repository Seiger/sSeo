<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Define immutable part names, bounded set policy and public/local index references.
 *
 * This helper performs no transport or filesystem access. Only generated sibling
 * names may use the local index extension; arbitrary HTTP loc values remain data.
 *
 * @since 1.4.0
 */
final class SitemapParts
{
    public const PI_TARGET = 'sseo-local-v1';
    public const DEFAULTS = ['max_parts' => 1000, 'max_total_urls' => 1000000];

    /** Validate operator-owned aggregate limits; overrides may only lower finite defaults. @since 1.4.0 */
    public static function limits(mixed $value): array
    {
        if (!is_array($value)) { throw new InvalidArgumentException('Invalid sitemap split limits.'); }
        $limits = self::DEFAULTS;
        foreach ($value as $key => $limit) {
            if (!array_key_exists($key, $limits) || !is_int($limit) || $limit < 1 || $limit > self::DEFAULTS[$key]) {
                throw new InvalidArgumentException('Invalid sitemap split limits.');
            }
            $limits[$key] = $limit;
        }
        return $limits;
    }

    /** Recognize one literal generated basename, without separators, encoding or path repair. @since 1.4.0 */
    public static function isName(string $name): bool
    {
        return preg_match('/\Asitemap-[0-9a-f]{32}-[1-9][0-9]{0,3}\.xml\z/', $name) === 1;
    }

    /** Accept a complete ASCII HTTP(S) directory URL without query, fragment or dot segments. @since 1.4.0 */
    public static function base(mixed $value): ?string
    {
        $normalized = RedirectTarget::normalize($value);
        if ($normalized === null || !preg_match('~\Ahttps?://~', $normalized) || strpbrk($normalized, '?#') !== false) { return null; }
        $parts = CanonicalUrl::reference($normalized);
        if ($parts === null || $parts['origin'] === null || preg_match('~(?:\A|/)(?:\.|\.\.)(?:/|\z)~', rawurldecode($parts['path']))) { return null; }
        return $parts['origin'] . '/' . ltrim(rtrim($parts['path'], '/') . '/', '/');
    }

    /** Select only a registered origin under the shared WWW policy, retaining its installation path. @since 1.4.0 */
    public static function registeredBase(mixed $candidate, array $registrations, int $www = 0): ?string
    {
        $base = self::base($candidate);
        if ($base === null) { return null; }
        $reference = CanonicalUrl::reference($base);
        $origin = TrustedOrigin::normalize($reference['origin'], $www);
        if ($origin === null) { return null; }
        foreach ($registrations as $registration) {
            if (TrustedOrigin::normalize($registration, $www) === $origin) { return $origin . $reference['path']; }
        }
        return null;
    }

    /**
     * Resolve only an explicitly annotated generated loc to its literal sibling.
     *
     * The annotation does not authorize content: LocalSitemapPolicy must still
     * resolve the sibling under allowed roots before opening it. No URL is fetched.
     *
     * @since 1.4.0
     */
    public static function local(string $loc, ?string $name): ?string
    {
        if ($name === null || !self::isName($name) || !str_ends_with($loc, '/' . $name)) { return null; }
        $base = substr($loc, 0, -strlen($name));
        return self::base($base) === $base ? $name : null;
    }

    /** Build a bounded public index with explicit local sibling annotations, never absolute disk paths. @since 1.4.0 */
    public static function index(array $names, string $base): string
    {
        if (self::base($base) !== $base || $names === []) { throw new InvalidArgumentException('Invalid sitemap index base.'); }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;
        $footer = '</sitemapindex>' . PHP_EOL;
        $budget = new SitemapWriteBudget([], strlen($xml) + strlen($footer));
        foreach ($names as $name) {
            if (!is_string($name) || !self::isName($name)) { throw new InvalidArgumentException('Invalid sitemap part name.'); }
            if (strlen($base . $name) > 2048) { throw new InvalidArgumentException('Sitemap part URL exceeds 2048 bytes.'); }
            $entry = '    <sitemap><?' . self::PI_TARGET . ' ' . $name . '?><loc>'
                . htmlspecialchars($base . $name, ENT_XML1 | ENT_QUOTES, 'UTF-8', true) . '</loc></sitemap>' . PHP_EOL;
            $budget->accept($entry); $xml .= $entry;
        }
        return $xml . $footer;
    }
}
