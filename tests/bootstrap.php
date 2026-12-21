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
