<?php

// routes/material/platform.php — owned by P6

use App\Http\Controllers\NotificationOpenController;
use App\Http\Controllers\StationAdministrationController;
use App\Http\Middleware\EnsureFeatureEnabled;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureFeatureEnabled::class.':starter.features.notifications')->group(function (): void {
        Route::get('notifications/{notification}/open', NotificationOpenController::class)
            ->whereUuid('notification')
            ->name('notifications.open');
    });

    // Platform oversight of every station (stations.administer): deliberately not behind EnsureActiveStation.
    Route::get('stations/administration', [StationAdministrationController::class, 'index'])
        ->name('stations.admin.index')
        ->withHead(title: 'Administration des stations');
    Route::post('stations/administration/{station}/owner', [StationAdministrationController::class, 'assignManager'])
        ->whereNumber('station')
        ->name('stations.admin.owner');
    Route::post('stations/administration/{station}/archive', [StationAdministrationController::class, 'archive'])
        ->whereNumber('station')
        ->name('stations.admin.archive');
    Route::delete('stations/administration/{station}/archive', [StationAdministrationController::class, 'restore'])
        ->whereNumber('station')
        ->name('stations.admin.restore');
});
