<?php

// routes/material/checkouts.php — owned by P4

use App\Http\Controllers\CheckoutCartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\ReservationCheckoutController;
use App\Http\Controllers\ReservationReturnController;
use App\Http\Controllers\ScanController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::get('scan/equipment/{equipment_item}', [ScanController::class, 'showEquipment'])->name('scan.equipment.show');
    Route::get('scan/kits/{kit}', [ScanController::class, 'showKit'])->name('scan.kits.show');
    Route::get('evidence/{condition_report}/{media}', EvidenceController::class)->name('evidence.show');

    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::get('checkouts/create', [CheckoutController::class, 'create'])
            ->withHead(title: 'Scanner et sortir')
            ->name('checkouts.create');
        Route::get('checkouts/lookup', [CheckoutController::class, 'lookup'])->name('checkouts.lookup');
        Route::post('checkouts', [CheckoutController::class, 'store'])->name('checkouts.store');
        Route::post('checkouts/cart/equipment/{equipment_item}', [CheckoutCartController::class, 'storeEquipment'])
            ->block()
            ->name('checkouts.cart.equipment.store');
        Route::delete('checkouts/cart/equipment/{equipment_item}', [CheckoutCartController::class, 'destroyEquipment'])
            ->block()
            ->name('checkouts.cart.equipment.destroy');
        Route::post('checkouts/cart/kits/{kit}', [CheckoutCartController::class, 'storeKit'])
            ->block()
            ->name('checkouts.cart.kits.store');
        Route::delete('checkouts/cart/kits/{kit}', [CheckoutCartController::class, 'destroyKit'])
            ->block()
            ->name('checkouts.cart.kits.destroy');
        Route::delete('checkouts/cart', [CheckoutCartController::class, 'destroy'])
            ->block()
            ->name('checkouts.cart.destroy');

        Route::post('reservations/{reservation}/checkout', ReservationCheckoutController::class)->name('reservations.checkout');
        Route::post('reservations/{reservation}/returns', [ReservationReturnController::class, 'store'])->name('reservations.returns.store');
        Route::patch('reservations/{reservation}/returns', [ReservationReturnController::class, 'update'])->name('reservations.returns.update');

        Route::get('ledger', [LedgerController::class, 'index'])
            ->withHead(title: 'Registre du matériel')
            ->name('ledger.index');
        Route::get('ledger/export', [LedgerController::class, 'export'])
            ->middleware('throttle:10,1')
            ->name('ledger.export');
        Route::post('ledger/{ledger_entry}/corrections', [LedgerController::class, 'correct'])->name('ledger.corrections.store');
        Route::get('equipment/{equipment_item}/ledger/export', [LedgerController::class, 'exportEquipment'])
            ->middleware('throttle:10,1')
            ->name('equipment.ledger.export');
    });
});
