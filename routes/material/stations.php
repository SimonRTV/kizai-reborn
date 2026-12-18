<?php

// routes/material/stations.php — owned by P1

use App\Http\Controllers\EquipmentCategoryController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\StationController;
use App\Http\Controllers\StationInvitationController;
use App\Http\Controllers\StationRoleController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->group(function (): void {
    Route::get('invitations/{station_invitation}', [StationInvitationController::class, 'show'])
        ->middleware('signed')
        ->name('invitations.show')
        ->withHead(title: 'Invitation');
});

Route::post('invitations/{station_invitation}/switch-account', [StationInvitationController::class, 'switchAccount'])
    ->middleware(['auth', 'signed'])
    ->name('invitations.switch-account');

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::get('stations/create', [StationController::class, 'create'])
        ->name('stations.create')
        ->withHead(title: 'Créer une station');
    Route::post('stations', [StationController::class, 'store'])->name('stations.store');
    Route::post('stations/{station}/switch', [StationController::class, 'switch'])->name('stations.switch');
    Route::post('invitations/{station_invitation}', [StationInvitationController::class, 'accept'])
        ->middleware('signed')
        ->name('invitations.accept');

    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::get('station/settings', [StationController::class, 'edit'])
            ->name('station.edit')
            ->withHead(title: 'Paramètres de la station');
        Route::patch('station/settings', [StationController::class, 'update'])->name('station.update');
        Route::patch('station/members/{user}', [StationController::class, 'updateMember'])->name('station.members.update');
        Route::delete('station/members/{user}', [StationController::class, 'removeMember'])->name('station.members.destroy');
        Route::post('station/invitations', [StationInvitationController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('station.invitations.store');
        Route::post('station/invitations/{station_invitation}/resend', [StationInvitationController::class, 'resend'])
            ->middleware('throttle:6,1,station-invitation-resend')
            ->name('station.invitations.resend');
        Route::delete('station/invitations/{station_invitation}', [StationInvitationController::class, 'destroy'])
            ->name('station.invitations.destroy');

        Route::get('station/settings/roles', [StationRoleController::class, 'edit'])
            ->name('station.roles.edit')
            ->withHead(title: 'Rôles de la station');
        Route::put('station/settings/roles', [StationRoleController::class, 'update'])->name('station.roles.update');

        Route::get('station/settings/locations', [LocationController::class, 'index'])
            ->name('locations.index')
            ->withHead(title: 'Emplacements de la station');
        Route::get('station/settings/categories', [EquipmentCategoryController::class, 'index'])
            ->name('equipment-categories.index')
            ->withHead(title: 'Catégories de matériel');

        Route::resource('locations', LocationController::class)->only(['store', 'update']);
        Route::resource('equipment-categories', EquipmentCategoryController::class)
            ->parameters(['equipment-categories' => 'equipment_category'])
            ->only(['store', 'update']);
    });
});
