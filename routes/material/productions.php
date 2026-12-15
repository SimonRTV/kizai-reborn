<?php

// routes/material/productions.php — productions (shoots, programmes) and their equipment manifests

use App\Http\Controllers\ProductionController;
use App\Http\Controllers\ProductionManifestController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::resource('productions', ProductionController::class)->whereUlid('production');
        Route::post('productions/{production}/restore', [ProductionController::class, 'restore'])
            ->whereUlid('production')
            ->name('productions.restore');
        Route::get('productions/{production}/manifest', [ProductionManifestController::class, 'production'])
            ->whereUlid('production')
            ->middleware('throttle:10,1')
            ->name('productions.manifest');
        Route::get('productions/{production}/manifest/pdf', [ProductionManifestController::class, 'productionPdf'])
            ->whereUlid('production')
            ->middleware('throttle:10,1')
            ->name('productions.manifest.pdf');
        Route::get('reservations/{reservation}/manifest', [ProductionManifestController::class, 'reservation'])
            ->whereUlid('reservation')
            ->middleware('throttle:10,1')
            ->name('reservations.manifest');
        Route::get('reservations/{reservation}/manifest/pdf', [ProductionManifestController::class, 'reservationPdf'])
            ->whereUlid('reservation')
            ->middleware('throttle:10,1')
            ->name('reservations.manifest.pdf');
    });
});
