<?php

$composerAutoload = getenv('PACKAGE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
}

// Always test this checkout, even when dependencies include another installed sSeo.
// Pure support tests can also run standalone without an Evolution CMS dependency tree.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Seiger\\sSeo\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);
