<?php

namespace Seiger\sSeo\Tests\Fixtures\ResourceSeo {
    /** Keep event validation messages inert without booting the application translator. @since 1.4.0 */
    function trans(string $key): string { return $key; }

    use EvolutionCMS\Core;
    use Illuminate\Http\Request;
    use RuntimeException;

    /**
     * Supply manager context without a CMS bootstrap, network, or session store.
     *
     * @since 1.4.0
     */
    final class Context
    {
        public static ?Core $core = null;
        public static ?Request $request = null;
        public static array $rendered = [];
    }

    /**
     * Stop an admitted controller immediately after its real memory-only writer.
     *
     * @since 1.4.0
     */
    final class Saved extends RuntimeException {}

    /**
     * Keep the production writer while replacing sitemap I/O and final navigation.
     *
     * @since 1.4.0
     */
    final class Writer extends \Seiger\sSeo\sSeo
    {
        public bool $stopAfterSave = false;
        public array $writes = [];
        public ?array $registeredSites = null;

        /** Supply controlled registered sites for event transport tests, or the real adapter. @since 1.4.0 */
        protected function resourceSeoDomains(): array { return $this->registeredSites ?? parent::resourceSeoDomains(); }

        /**
         * Persist through the production writer against the injected memory DB.
         *
         * @param mixed $data Authorized SEO envelope.
         * @return void
         * @since 1.4.0
         */
        public function updateSeoFields($data)
        {
            $this->writes[] = $data;
            parent::updateSeoFields($data);
            if ($this->stopAfterSave) {
                throw new Saved();
            }
        }

        /**
         * Prevent the real save listener from generating any filesystem sitemap.
         *
         * @param int $id Server event target, unused in this isolated fixture.
         * @return void
         * @since 1.4.0
         */
        public function generateSitemap(int $id = 0) {}
    }

    /**
     * Capture view data without rendering manager assets or starting the CMS.
     *
     * @since 1.4.0
     */
    final class View
    {
        /**
         * Return an inert representation of an authorized editor.
         *
         * @return string Fixture HTML.
         * @since 1.4.0
         */
        public function render(): string { return '<p>authorized SEO</p>'; }
    }

    /**
     * Return the supplied manager double without resolving the CMS singleton.
     *
     * @return Core Supplied manager double only.
     * @since 1.4.0
     */
    function evo(): Core { return Context::$core; }

    /**
     * Return the in-process request without any HTTP transport.
     *
     * @return Request Supplied request only.
     * @since 1.4.0
     */
    function request(): Request { return Context::$request; }

    /**
     * Record the actual listener's selected SEO values without view I/O.
     *
     * @param string $name Production template name.
     * @param array $data Authorized view data.
     * @return View Inert view fixture.
     * @since 1.4.0
     */
    function view(string $name, array $data): View
    {
        Context::$rendered = $data;
        return new View();
    }
}

namespace Seiger\sSeo\Controllers {
    use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;

    /**
     * Supply the manager identity to the unchanged production controller method.
     *
     * @return \EvolutionCMS\Core Supplied manager double only.
     * @since 1.4.0
     */
    function evo(): \EvolutionCMS\Core { return Context::$core; }

    /**
     * Supply the controlled POST payload to the production controller method.
     *
     * @return \Illuminate\Http\Request Supplied request only.
     * @since 1.4.0
     */
    function request(): \Illuminate\Http\Request { return Context::$request; }
}

namespace Seiger\sSeo {
    /** Keep validation messages inert without constructing a translator/application. @since 1.4.0 */
    function trans(string $key): string { return $key; }

    /**
     * Provide configuration to the real writer without resolving a CMS singleton.
     *
     * @return \EvolutionCMS\Core Supplied manager double only.
     * @since 1.4.0
     */
    function evo(): \EvolutionCMS\Core { return Tests\Fixtures\ResourceSeo\Context::$core; }
}
