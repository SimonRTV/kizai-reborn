<?php

// routes/material/reservations.php — owned by P3

use App\Http\Controllers\PlanningController;
use App\Http\Controllers\ReservationApprovalController;
use App\Http\Controllers\ReservationAvailabilityController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ReservationExtensionController;
use App\Http\Controllers\ReservationPackingController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::get('reservations/availability', ReservationAvailabilityController::class)
            ->name('reservations.availability');

        Route::resource('reservations', ReservationController::class);

        Route::post('reservations/{reservation}/approve', [ReservationApprovalController::class, 'approve'])
            ->name('reservations.approve');
        Route::post('reservations/{reservation}/reject', [ReservationApprovalController::class, 'reject'])
            ->name('reservations.reject');
        Route::patch('reservations/{reservation}/extend', ReservationExtensionController::class)
            ->whereUlid('reservation')
            ->name('reservations.extend');

        Route::get('planning', [PlanningController::class, 'index'])
            ->withHead(title: 'Planning')
            ->name('planning.index');

        Route::get('reservations/{reservation}/packing', [ReservationPackingController::class, 'show'])
            ->name('reservations.packing.show');
        Route::post('reservations/{reservation}/packing/scans', [ReservationPackingController::class, 'store'])
            ->name('reservations.packing.scans.store');
        Route::delete('reservations/{reservation}/packing', [ReservationPackingController::class, 'destroy'])
            ->name('reservations.packing.destroy');
    });
});
