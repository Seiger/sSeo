<?php namespace Seiger\sSeo\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Select a canonical HTTP origin from operator-controlled domain registrations.
 *
 * Request-derived site_url/EVO_SITE_URL never seed the allowlist. HttpFoundation
 * owns proxy trust; this class neither changes that global policy nor resolves DNS.
 *
 * @since 1.4.0
 */
final class TrustedOrigin
{
    /**
     * Read explicit origins, or registered CMS/multisite hosts with the CMS scheme.
     *
     * A nonempty explicit list replaces automatic sources. Malformed configuration
     * fails closed; a missing multisite table contributes no domains during setup.
     *
     * @param callable(string, mixed): mixed $setting CMS getConfig reader, never request-derived site_url.
     * @param mixed $explicit Optional configured list of complete canonical origins.
     * @return array List to validate before use; no request header is included.
     * @since 1.4.0
     */
    public static function configured(callable $setting, mixed $explicit): array
    {
        if ($explicit !== [] && $explicit !== null) {
            return is_array($explicit) ? array_values($explicit) : [];
        }
        $scheme = $setting('server_protocol', 'http');
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return [];
        }
        $hosts = $setting('valid_hostnames', '');
        $hosts = is_string($hosts) ? explode(',', $hosts) : (is_array($hosts) ? $hosts : []);
        if ($setting('check_sMultisite', false) && Schema::hasTable('s_multisites')) {
            $hosts = array_merge($hosts, DB::table('s_multisites')->where('active', 1)->pluck('domain')->all());
        }
        $origins = [];
        foreach ($hosts as $host) {
            if (is_string($host) && trim($host) !== '') {
                $origins[] = strtolower($scheme) . '://' . trim($host);
            }
        }
        return $origins;
    }

    /**
     * Match the effective request authority to a registered canonical origin.
     *
     * Only explicitly trusted proxy headers influence the effective request.
     * WWW policy permits the corresponding www/non-www spelling of a registered
     * DNS host. Ports are exact apart from each scheme's standard default port.
     * Ambiguous registrations with different destinations produce no redirect.
     *
     * @param array $server SAPI-style request metadata; never modified in place.
     * @param array $origins Operator-controlled origins, not request URLs.
     * @param int $www 0 preserves the registered host, 1 removes www, 2 adds www.
     * @return array{origin: string, scheme: string, authority: string, request_scheme: string, request_authority: string, redirect: bool}|null Validated target, or no canonicalization.
     * @since 1.4.0
     */
    public static function resolve(array $server, array $origins, int $www = 0): ?array
    {
        $uri = $server['REQUEST_URI'] ?? null;
        if (!is_string($uri) || !str_starts_with($uri, '/') || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) {
            return null;
        }
        $raw = self::authority($server['HTTP_HOST'] ?? null);
        if ($raw === null || !in_array($www, [0, 1, 2], true)) {
            return null;
        }
        $server['HTTP_HOST'] = self::formatAuthority($raw);
        if (!isset($server['HTTPS']) && (($server['REQUEST_SCHEME'] ?? null) === 'https'
            || (string)($server['SERVER_PORT'] ?? '') === '443')) {
            $server['HTTPS'] = 'on';
        }
        try {
            $request = new Request(server: $server);
            $requestScheme = $request->getScheme();
            $requested = self::authority($request->getHttpHost());
        } catch (RequestExceptionInterface) {
            return null;
        }
        if ($requested === null) {
            return null;
        }
        $requested = self::withoutDefaultPort($requested, $requestScheme);
        $matches = [];
        foreach ($origins as $origin) {
            $registered = self::origin($origin);
            if ($registered === null || $requested['port'] !== $registered['port']
                || self::www($requested['host'], $www) !== self::www($registered['host'], $www)) {
                continue;
            }
            $registered['host'] = self::www($registered['host'], $www);
            $authority = self::formatAuthority($registered);
            if (self::authority($authority) === null) {
                continue;
            }
            $destination = $registered['scheme'] . '://' . $authority;
            $matches[$destination] = [
                'origin' => $destination,
                'scheme' => $registered['scheme'],
                'authority' => $authority,
                'request_scheme' => $requestScheme,
                'request_authority' => self::formatAuthority($requested),
                'redirect' => $registered['scheme'] !== $requestScheme || $authority !== self::formatAuthority($requested),
            ];
        }
        return count($matches) === 1 ? reset($matches) : null;
    }

    /**
     * Accept a complete HTTP(S) origin, without userinfo, paths, query or fragment.
     *
     * @param mixed $origin Configured value; only strings are accepted.
     * @return array{scheme: string, host: string, port: ?int}|null Normalized registration.
     * @since 1.4.0
     */
    private static function origin(mixed $origin): ?array
    {
        if (!is_string($origin) || !preg_match('~\A(https?)://([^/?#]+)(?:/)?\z~i', $origin, $parts)) {
            return null;
        }
        $authority = self::authority($parts[2]);
        return $authority === null ? null : ['scheme' => strtolower($parts[1])]
            + self::withoutDefaultPort($authority, strtolower($parts[1]));
    }

    /**
     * Normalize a complete registered origin for consumers outside redirect decisions.
     *
     * Uses the same strict scheme/authority parser, default-port rules and optional
     * WWW policy as resolve(). This does not authorize an unregistered request.
     *
     * @param mixed $value Complete HTTP(S) origin, without path/query/userinfo.
     * @param int $www Existing package WWW setting.
     * @return string|null Normalized origin or invalid input.
     * @since 1.4.0
     */
    public static function normalize(mixed $value, int $www = 0): ?string
    {
        if (!in_array($www, [0, 1, 2], true) || ($origin = self::origin($value)) === null) {
            return null;
        }
        $origin['host'] = self::www($origin['host'], $www);
        $authority = self::formatAuthority($origin);
        return self::authority($authority) === null ? null : $origin['scheme'] . '://' . $authority;
    }

    /**
     * Parse a host/port without URL parser repairs or browser-ambiguous IP forms.
     *
     * IDNs use UTS #46 when available, including Symfony's loaded IDNA polyfill.
     * Otherwise Unicode registrations fail closed and may be supplied as punycode.
     *
     * @param mixed $value Raw authority, without a scheme.
     * @return array{host: string, port: ?int}|null Canonical DNS/IP and explicit port.
     * @since 1.4.0
     */
    private static function authority(mixed $value): ?array
    {
        if (!is_string($value) || $value === '' || strlen($value) > 1024 || preg_match('~[\x00-\x20\x7f/@?#%\\\\]~', $value)) {
            return null;
        }
        if (str_starts_with($value, '[')) {
            if (!preg_match('/\A(\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?\z/i', $value, $parts)
                || !filter_var(substr($parts[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return null;
            }
            $host = '[' . inet_ntop(inet_pton(substr($parts[1], 1, -1))) . ']';
        } else {
            if (!preg_match('/\A([^:]+)(?::([0-9]{1,5}))?\z/u', $value, $parts)) {
                return null;
            }
            $host = strtolower($parts[1]);
            if (preg_match('/[^\x00-\x7f]/', $host)) {
                if (!function_exists('idn_to_ascii')) {
                    return null;
                }
                $info = [];
                $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46, $info);
                if ($host === false || ($info['errors'] ?? 1) !== 0) {
                    return null;
                }
            }
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                if (strlen($host) > 253 || !preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host)) {
                    return null;
                }
                $last = substr($host, (strrpos($host, '.') ?: -1) + 1);
                if (ctype_digit($last) || preg_match('/\A0x[0-9a-f]+\z/', $last)) {
                    return null;
                }
            }
        }
        $port = isset($parts[2]) ? (int)$parts[2] : null;
        return $port !== null && ($port < 1 || $port > 65535) ? null : ['host' => $host, 'port' => $port];
    }

    /**
     * Equate an explicit standard port with its scheme's implicit port only.
     *
     * @param array{host: string, port: ?int} $authority Parsed host and port.
     * @param string $scheme Validated HTTP scheme.
     * @return array{host: string, port: ?int} Normalized authority.
     * @since 1.4.0
     */
    private static function withoutDefaultPort(array $authority, string $scheme): array
    {
        if ($authority['port'] === ($scheme === 'https' ? 443 : 80)) {
            $authority['port'] = null;
        }
        return $authority;
    }

    /**
     * Apply the existing WWW setting to DNS names, leaving IP literals unchanged.
     *
     * @param string $host Validated DNS name or bracketed IP literal.
     * @param int $mode Validated setting.
     * @return string Canonical DNS/IP spelling.
     * @since 1.4.0
     */
    private static function www(string $host, int $mode): string
    {
        if (str_starts_with($host, '[') || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }
        return match ($mode) {
            1 => str_starts_with($host, 'www.') ? substr($host, 4) : $host,
            2 => str_starts_with($host, 'www.') ? $host : 'www.' . $host,
            default => $host,
        };
    }

    /**
     * Build header-safe authority text exclusively from validated components.
     *
     * @param array{host: string, port: ?int} $parts Parsed host and port.
     * @return string Host and optional nondefault port.
     * @since 1.4.0
     */
    private static function formatAuthority(array $parts): string
    {
        return $parts['host'] . ($parts['port'] === null ? '' : ':' . $parts['port']);
    }
}
