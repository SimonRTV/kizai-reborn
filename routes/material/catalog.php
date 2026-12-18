<?php

// routes/material/catalog.php — owned by P2

use App\Http\Controllers\CatalogImageController;
use App\Http\Controllers\EquipmentItemController;
use App\Http\Controllers\KitController;
use App\Http\Controllers\QrLabelController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::get('equipment/export', [EquipmentItemController::class, 'export'])
            ->middleware('throttle:10,1')
            ->name('equipment.export');
        Route::get('equipment/import-template', [EquipmentItemController::class, 'importTemplate'])
            ->middleware('throttle:10,1')
            ->name('equipment.import-template');
        Route::resource('equipment', EquipmentItemController::class)
            ->parameters(['equipment' => 'equipment_item'])
            ->where(['equipment_item' => '[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}']);
        Route::post('equipment/{equipment_item}/reactivate', [EquipmentItemController::class, 'reactivate'])
            ->whereUlid('equipment_item')
            ->name('equipment.reactivate');
        Route::post('equipment/{equipment_item}/condition', [EquipmentItemController::class, 'updateCondition'])
            ->whereUlid('equipment_item')
            ->name('equipment.condition');
        Route::get('equipment/{equipment_item}/image', [CatalogImageController::class, 'equipment'])
            ->whereUlid('equipment_item')
            ->name('equipment.image');

        Route::resource('kits', KitController::class)
            ->only(['index', 'store', 'show', 'update', 'destroy'])
            ->where(['kit' => '[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}']);
        Route::post('kits/{kit}/restore', [KitController::class, 'restore'])
            ->whereUlid('kit')
            ->name('kits.restore');
        Route::get('kits/{kit}/image', [CatalogImageController::class, 'kit'])
            ->whereUlid('kit')
            ->name('kits.image');

        Route::get('qr-labels', [QrLabelController::class, 'index'])
            ->name('qr-labels.index')
            ->withHead(title: 'Étiquettes QR');
        // GET for small selections (direct links), POST for large or filter-based selections.
        Route::match(['GET', 'POST'], 'qr-labels/print', [QrLabelController::class, 'print'])
            ->name('qr-labels.print')
            ->withHead(title: 'Impression des étiquettes');
    });
});
