<?php

// routes/material/vehicles.php — production vans: chassis, fitted loadout and cargo space

use App\Http\Controllers\VehicleController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::resource('vehicles', VehicleController::class)->whereUlid('vehicle');
        Route::post('vehicles/{vehicle}/restore', [VehicleController::class, 'restore'])
            ->whereUlid('vehicle')
            ->name('vehicles.restore');
    });
});
