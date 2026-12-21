# Strict dependency checks on PHP 8.4–8.6

The complete PHPUnit suite uses real Illuminate and Carbon code, including Eloquent saves. Warnings, notices and deprecations fail the run. No baseline, source exclusion, error-handler filter or error-reporting reduction is used.

The previously used local core was older than the supported upstream profiles: Illuminate Support 12.67.0 called deprecated `mb_split()` and Carbon 3.13.2 called deprecated `spl_object_hash()`. Fresh dependency smoke tests reproduce both failures on PHP 8.6, including Carbon mutation after cloning.

The CI matrix now pins both reference cores:

| Profile | Upstream commit | Illuminate compatibility |
| --- | --- | --- |
| Evolution tag 3.5.12 + CSRF null-action backport | `500d221e4f9a0a565043a08299270f95af4358f7` | Official CMS pre-autoload backports for Illuminate 12 |
| Evolution 3.6.x | `961b716ab56eb1c16b8884e5521182e657761ca1` | Released Illuminate 13 implementations |

The official [3.5.12 dependency hook](https://github.com/evolution-cms/evolution/blob/500d221e4f9a0a565043a08299270f95af4358f7/core/functions/patch-illuminate.php) invokes the CMS's checked compatibility service. It changes deprecated dependency calls and session contracts, validates unfamiliar source, and does not filter diagnostics. The [3.6.x manifest](https://github.com/evolution-cms/evolution/blob/961b716ab56eb1c16b8884e5521182e657761ca1/core/composer.json) already uses Illuminate 13.

The CSRF route tests additionally expose a Core **3.5.12** deprecation on PHP **8.5/8.6**: read-only requests without a valid action ID use `null` as an array offset in `VerifyCsrfToken::requiresVerification()`. The unpatched full suite exits **1**. The test-profile-only [CSRF patch](evolution35-csrf-null-action.patch) backports the existing `$action !== null` check from [the pinned 3.6 middleware](https://github.com/evolution-cms/evolution/blob/961b716ab56eb1c16b8884e5521182e657761ca1/core/src/Middleware/VerifyCsrfToken.php#L183). It avoids that operation without changing token matching, method/action policy or refusal handling. The missing-action tests remain enabled under the normal strict error handler. This is an explicit patched profile, not a claim that pristine 3.5.12 passes. No package runtime replacement class or automatic host patcher is installed.

Carbon [3.14.0](https://github.com/CarbonPHP/carbon/releases/tag/3.14.0) uses object IDs in construction, cloning and property mutation. sSeo requires Carbon `^3.14`; CI pins released Carbon [3.15.2](https://github.com/CarbonPHP/carbon/releases/tag/3.15.2). The upstream Illuminate whitespace change is [Laravel #60012](https://github.com/laravel/framework/pull/60012).

Use a disposable checkout of either pinned reference core. Prepare it with Composer 2.11.4 on a current PHP 8.4 patch release; do not use a site's installed core as the test workspace:

```sh
# For the pinned 3.5.12 profile only, from this sSeo checkout:
git -C /temporary/evolution apply --check "$PWD/tests/ci/evolution35-csrf-null-action.patch"
git -C /temporary/evolution apply "$PWD/tests/ci/evolution35-csrf-null-action.patch"
# Omit the preceding two lines for 3.6.x.
composer update --working-dir=/temporary/evolution/core nesbot/carbon \
  --with=nesbot/carbon:3.15.2 --minimal-changes --no-dev \
  --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
if [ -f /temporary/evolution/core/functions/patch-illuminate.php ]; then
  php /temporary/evolution/core/functions/patch-illuminate.php
fi
composer check-platform-reqs --working-dir=/temporary/evolution/core --no-dev
export PACKAGE_AUTOLOAD=/temporary/evolution/core/vendor/autoload.php
```

CMS lifecycle scripts and Composer plugins remain disabled. Only the inspected upstream compatibility hook is invoked explicitly, since `--no-scripts` would otherwise omit this required dependency preparation on CMS 3.5. No CMS application, site database or migration is started by preparation.

Select PHP 8.4, 8.5 or 8.6 and run the same complete suite with PHPUnit 11.5.58:

```sh
php -d error_reporting=-1 /path/to/phpunit.phar -c phpunit.xml.dist \
  --do-not-cache-result --fail-on-warning --fail-on-deprecation \
  --fail-on-notice --fail-on-phpunit-deprecation
```

`DependencyCompatibilityTest` exercises uncached ASCII/Unicode Studly conversion and real mutable/immutable Carbon construction, cloning, mutation and serialization. `ResourceSeoAccessTest` retains the actual Eloquent writer against SQLite in memory. Preparation and test versions are recorded separately, so an outdated dependency tree cannot be mistaken for a package-code failure or a successful compatibility run.

CI also retains the separate runtime regression scripts. Their canonical redirect fixture starts a local HTTP server; it is not part of PHPUnit. A green local PHPUnit run alone does not claim that these scripts or remote Actions have run.

For a PHP 8.6 deployment, use a compatible CMS dependency tree and Carbon `^3.14`, and preserve the CMS's dependency preparation hook. Updating sSeo alone cannot repair an old host's Illuminate vendor files. The test profiles do not modify the existing local core or a deployed site.

For a strict PHP 8.5/8.6 deployment of Core 3.5.12, the host also needs the CSRF null-action correction (or a later Core release that contains it). Apply it through the host's maintained Core deployment process; the CI patch is not applied to an installed site by sSeo. It deliberately fails `git apply --check` on unexpected/already changed source, so reassess/remove the profile backport when updating the pinned Core. The 3.6 profile needs no CSRF patch.
