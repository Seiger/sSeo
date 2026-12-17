# Runtime regression checks

Run each `*-test.php` with `PACKAGE_AUTOLOAD` pointing at the prepared Evolution dependency copy described in [the strict test profile](../ci/README.md). The test bootstrap loads this package from the checkout ahead of any consumer classmap. Fixtures use isolated SQLite databases and temporary files; no site database is used. The CI matrix executes PHP 8.4, 8.5 and 8.6 with the same dependency fixes and treats PHPUnit warnings, notices and deprecations as failures.
