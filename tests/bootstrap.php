<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;

$autoload = getenv('PACKAGE_AUTOLOAD') ?: dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('Run composer install in sSeo or set PACKAGE_AUTOLOAD to a prepared Evolution core autoloader.');
}

require $autoload;

// Prepend an independent loader so a host classmap cannot shadow this checkout.
$package = new ClassLoader();
$package->addPsr4('Seiger\\sSeo\\', dirname(__DIR__) . '/src');

// The standalone Evolution distribution declares its own PSR-4 map in core/composer.json.
if (!class_exists(EvolutionCMS\ServiceProvider::class)) {
    $core = InstalledVersions::getInstallPath('evolution-cms/evolution');
    $package->addPsr4('EvolutionCMS\\', $core . '/core/src');
}

$package->register(true);

// Match the Core text helper without booting a manager session or registering global evo().
if (!function_exists('removeSanitizeSeed')) {
    /** Strip the fixture's Core seed from submitted editor text. @since 2.0.0 */
    function removeSanitizeSeed(string $value): string
    {
        return defined('EVO_SANITIZE_SEED') ? str_replace(EVO_SANITIZE_SEED, '', $value) : $value;
    }
}
