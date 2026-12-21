<?php

use Illuminate\Support\Facades\Route;
use EvolutionCMS\Middleware\VerifyCsrfToken;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Http\Middleware\ManageSeoFiles;
use Seiger\sSeo\Http\Middleware\ManageSeoTemplates;
use Seiger\sSeo\Http\Middleware\ManageSeoSettings;
use Seiger\sSeo\Http\Middleware\ManageSeoRedirects;

// Keep the core CSRF guard even when a host customizes mgr; the router deduplicates it.
Route::middleware(['mgr', VerifyCsrfToken::class])->prefix('sseo/')->name('sSeo.')->group(function () {
    Route::get('dashboard', [sSeoController::class, 'dashboard'])->name('dashboard');
    Route::middleware(ManageSeoRedirects::class)->group(function () {
        Route::get('redirects', [sSeoController::class, 'redirects'])->name('redirects');
        Route::post('aredirect', [sSeoController::class, 'addRedirect'])->name('aredirect');
        Route::delete('dredirect', [sSeoController::class, 'delRedirect'])->name('dredirect');
    });
    Route::middleware(ManageSeoTemplates::class)->group(function () {
        Route::get('templates', [sSeoController::class, 'templates'])->name('templates');
        Route::post('templates', [sSeoController::class, 'updateTemplates'])->name('utemplates');
    });
    Route::middleware(ManageSeoFiles::class)->group(function () {
        Route::get('robots', [sSeoController::class, 'robots'])->name('robots');
        Route::post('robots', [sSeoController::class, 'updateRobots'])->name('urobots');
        Route::get('llms', [sSeoController::class, 'llms'])->name('llms');
        Route::post('llms', [sSeoController::class, 'updateLlms'])->name('ullms');
    });
    Route::middleware(ManageSeoSettings::class)->group(function () {
        Route::get('analytics', [sSeoController::class, 'analytics'])->name('analytics');
        Route::post('analytics', [sSeoController::class, 'updateAnalytics'])->name('uanalytics');
        Route::get('configure', [sSeoController::class, 'configure'])->name('configure');
        Route::post('configure', [sSeoController::class, 'updateConfigure'])->name('uconfigure');
    });
    Route::post('modulesave', [sSeoController::class, 'updateModuleFields'])->name('modulesave');
});
