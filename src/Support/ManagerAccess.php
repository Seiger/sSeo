<?php namespace Seiger\sSeo\Support;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Apply the same manager capabilities to routes and Livewire requests.
 *
 * @since 2.0.0
 */
final class ManagerAccess
{
    /** Resolve the current manager's access without relying on the rendered tab list. @since 2.0.0 */
    public static function allows(string $tab): bool
    {
        $core = evo();
        return match ($tab) {
            'configure', 'analytics' => SeoSettingsAccess::allows($core),
            'robots' => SeoFileAccess::allows($core),
            'templates' => SeoTemplateAccess::allows($core),
            'redirects' => SeoRedirectAccess::allows($core),
            'dashboard' => $core->isLoggedIn('mgr')
                && filter_var($core->getLoginUserID('mgr'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
                && $core->hasPermission('access_permissions', 'mgr'),
            default => false,
        };
    }

    /** Reject unauthorized reads, including rehydration after permission changes. @since 2.0.0 */
    public static function requireTab(string $tab): void
    {
        if (!self::allows($tab)) {
            throw new AccessDeniedHttpException();
        }
    }

    /** Recheck writes on the shared Livewire endpoint outside the sSeo route group. @since 2.0.0 */
    public static function requireWrite(string $tab): void
    {
        self::requireTab($tab);
        $request = request();
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $token = array_key_exists('_token', $body) ? $body['_token'] : $request->header('X-CSRF-TOKEN');
        $expected = $_SESSION['_token'] ?? null;
        if ($request->getRealMethod() !== 'POST' || !is_string($expected) || $expected === ''
            || !is_string($token) || !hash_equals($expected, $token)) {
            throw new HttpException(419);
        }
    }
}
