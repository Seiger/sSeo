<?php

namespace Seiger\sSeo\Tests\Fixtures\RedirectTransport {
    use EvolutionCMS\Core;

    /**
     * Record redirect row rendering and supply the isolated manager menu context.
     *
     * @since 1.4.0
     */
    final class Context
    {
        public static ?Core $core = null;
        public static int $enabled = 1;
        public static ?array $row = null;

        /**
         * Map the actual menu's route name to an inert local href.
         *
         * @param string $name Production named route.
         * @return string Fixture URL without a router or HTTP transport.
         * @since 1.4.0
         */
        public static function route(string $name): string { return '/sseo/' . substr($name, strlen('sSeo.')); }

        /**
         * Keep the fixture menu inactive without querying an application router.
         *
         * @return string Unrelated current route name.
         * @since 1.4.0
         */
        public static function currentRouteName(): string { return 'fixture'; }
    }

    /**
     * End a successful production insert at rendering, after real memory-only SQL.
     *
     * @since 1.4.0
     */
    final class RowView
    {
        /**
         * Return only a static row marker; manager templates have separate escaping tests.
         *
         * @return string Inert table fragment.
         * @since 1.4.0
         */
        public function render(): string { return '<tr>redirect fixture</tr>'; }
    }

    /**
     * Supply the one pagination cookie without a real request/session store.
     *
     * @since 1.4.0
     */
    final class Cookies
    {
        /**
         * Choose a small page size for the real paginator in controller tests.
         *
         * @param string $key Existing cookie name.
         * @param mixed $default Existing default for unrelated cookies.
         * @return mixed Two rows per page, or the supplied default.
         * @since 1.4.0
         */
        public function get(string $key, mixed $default = null): mixed { return $key === 'sSeoPerPage' ? 2 : $default; }
    }
}

namespace Seiger\sSeo\Tests\Fixtures\RedirectMenu {
    use EvolutionCMS\Core;
    use Seiger\sSeo\Tests\Fixtures\RedirectTransport\Context;

    /**
     * Supply only the menu's controlled manager double without CMS bootstrap.
     *
     * @return Core Fixture manager identity and rights.
     * @since 1.4.0
     */
    function evo(): Core { return Context::$core; }

    /**
     * Retain the existing enabled flag in a compiled production menu expression.
     *
     * @param string $key Production configuration path.
     * @param mixed $default Default for unrelated options.
     * @return mixed Inert feature flag or default.
     * @since 1.4.0
     */
    function config(string $key, mixed $default = null): mixed
    {
        return $key === 'seiger.settings.sSeo.redirects_enabled' ? Context::$enabled : $default;
    }
}

namespace Seiger\sSeo\Controllers {
    use Seiger\sSeo\Tests\Fixtures\RedirectTransport\Context;
    use Seiger\sSeo\Tests\Fixtures\RedirectTransport\RowView;

    /**
     * Capture the successful redirect insert's row model without building manager views.
     *
     * @param string $name Actual production partial name.
     * @param array $data Persisted Eloquent record passed to rendering.
     * @return RowView Inert view transport.
     * @since 1.4.0
     */
    function view(string $name, array $data): RowView
    {
        Context::$row = [$name, $data];
        return new RowView();
    }
}
