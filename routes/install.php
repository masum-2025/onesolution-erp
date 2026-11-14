<?php

use App\Platform\Install\Http\EnsureInstallPending;
use App\Platform\Install\Http\InstallController;
use Illuminate\Support\Facades\Route;

// The web installer (cPanel and other hosts without SSH). A 404 once installed.
Route::middleware([EnsureInstallPending::class, 'throttle:30,1'])->group(function () {
    Route::get('/install', [InstallController::class, 'show'])->name('install.show');
    Route::post('/install', [InstallController::class, 'submit'])->name('install.submit');
});
