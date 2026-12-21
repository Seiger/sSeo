<?php

namespace Seiger\sSeo\Support;

/**
 * Serialize sitemap entries as UTF-8 XML data with validated optional metadata.
 *
 * Invalid optional fields are omitted independently; invalid required loc text
 * rejects the entry. This does not establish URL origin policy or write files.
 *
 * @since 1.4.0
 */
final class SitemapXml
{
    /**
     * Accept only strings containing valid UTF-8 and XML 1.0 character code points.
     *
     * No replacement characters or object/scalar coercion can silently change a URL.
     *
     * @param mixed $value Raw loc from a caller-provided entry.
     * @return bool Whether the exact text can be represented in XML 1.0.
     * @since 1.4.0
     */
    public static function isText(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', $value) === 1;
    }

    /**
     * Encode one normalized loc and its independently validated optional fields.
     *
     * Values are raw text, not pre-escaped markup. Double encoding preserves literal
     * entity-looking URL text when an XML parser reads it back. Unknown fields are ignored.
     *
     * @param array<string, mixed> $url Entry with a caller-normalized loc.
     * @return string|null Complete url element, or null for invalid/missing loc text.
     * @since 1.4.0
     */
    public static function entry(array $url): ?string
    {
        $loc = $url['loc'] ?? null;
        if (!self::isText($loc) || $loc === '') {
            return null;
        }
        $fields = [
            'loc' => $loc,
            'lastmod' => self::lastmod($url['lastmod'] ?? null),
            'changefreq' => self::changefreq($url['changefreq'] ?? null),
            'priority' => self::priority($url['priority'] ?? null),
        ];
        $xml = '    <url>' . PHP_EOL;
        foreach ($fields as $name => $value) {
            if ($value !== null) {
                $encoded = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8', true);
                // XML parsers normalize literal CR; a character reference preserves the text.
                $encoded = str_replace("\r", '&#13;', $encoded);
                $xml .= '        <' . $name . '>' . $encoded . '</' . $name . '>' . PHP_EOL;
            }
        }
        return $xml . '    </url>' . PHP_EOL;
    }

    /**
     * Validate a real calendar date or a timezone-qualified timestamp without repairing it.
     *
     * The timestamp profile requires seconds, permits fractional seconds and accepts
     * Z or offsets up to +/-14:00. Years are 0001-9999; leap seconds and date-parser
     * rollovers are not accepted. Generators reuse this check before converting
     * known source dates; native date parsing is never used to repair this input.
     *
     * @param mixed $value Optional raw lastmod string.
     * @return string|null Original valid lexical value, otherwise no lastmod element.
     * @since 1.4.0
     */
    public static function lastmod(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})(?:T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]+)?(Z|[+-][0-9]{2}:[0-9]{2}))?\z/', $value, $parts) !== 1) {
            return null;
        }
        if ((int)$parts[1] === 0 || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            return null;
        }
        if (isset($parts[4])) {
            if ((int)$parts[4] > 23 || (int)$parts[5] > 59 || (int)$parts[6] > 59) {
                return null;
            }
            $offset = $parts[7];
            if ($offset !== 'Z') {
                $hours = (int)substr($offset, 1, 2);
                $minutes = (int)substr($offset, 4, 2);
                if ($hours > 14 || $minutes > 59 || ($hours === 14 && $minutes !== 0)) {
                    return null;
                }
            }
        }
        return $value;
    }

    /**
     * Keep only the seven protocol enumeration values, without coercion or case folding.
     *
     * @param mixed $value Optional raw changefreq.
     * @return string|null Valid hint or no changefreq element.
     * @since 1.4.0
     */
    private static function changefreq(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'], true) ? $value : null;
    }

    /**
     * Accept decimal priority in [0,1] without float rounding of caller strings.
     *
     * Native finite floats are converted to decimal XML lexical form, expanding
     * JSON's negative exponents rather than rounding small priorities to zero.
     * Signs, whitespace and exponent notation in strings are intentionally rejected.
     *
     * @param mixed $value Optional decimal string, integer or float.
     * @return string|null Valid decimal text or no priority element.
     * @since 1.4.0
     */
    private static function priority(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string)$value;
        } elseif (is_float($value)) {
            if (!is_finite($value) || $value < 0 || $value > 1) {
                return null;
            }
            $value = $value == 0.0 ? '0.0' : json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            if (str_contains($value, 'e')) {
                [$mantissa, $exponent] = explode('e', $value);
                $value = '0.' . str_repeat('0', -(int)$exponent - 1) . str_replace('.', '', $mantissa);
            }
        }
        return is_string($value) && preg_match('/\A(?:0(?:\.[0-9]+)?|1(?:\.0+)?)\z/', $value) === 1 ? $value : null;
    }
}
