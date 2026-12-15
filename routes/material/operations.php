<?php

// routes/material/operations.php — owned by P5

use App\Http\Controllers\EquipmentIssueController;
use App\Http\Controllers\EquipmentMaintenanceController;
use App\Http\Controllers\EquipmentMaintenanceImpactController;
use App\Http\Controllers\EquipmentServiceController;
use App\Http\Controllers\InventoryAuditController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\MaintenancePlanController;
use App\Http\Middleware\EnsureActiveStation;
use Illuminate\Support\Facades\Route;

Route::withHead(robots: 'none')->middleware(['auth', 'verified'])->group(function (): void {
    Route::middleware(EnsureActiveStation::class)->group(function (): void {
        Route::post('equipment/{equipment_item}/maintenance', EquipmentMaintenanceController::class)
            ->whereUlid('equipment_item')
            ->name('equipment.maintenance.store');
        Route::get('equipment/{equipment_item}/maintenance/impact', EquipmentMaintenanceImpactController::class)
            ->whereUlid('equipment_item')
            ->name('equipment.maintenance.impact');
        Route::post('equipment/{equipment_item}/return-to-service', EquipmentServiceController::class)
            ->whereUlid('equipment_item')
            ->name('equipment.return-to-service');
        Route::post('equipment/{equipment_item}/issues', [EquipmentIssueController::class, 'store'])
            ->whereUlid('equipment_item')
            ->name('equipment.issues.store');

        Route::get('issues', [EquipmentIssueController::class, 'index'])
            ->withHead(title: 'Incidents')
            ->name('issues.index');
        Route::patch('issues/{equipment_issue}', [EquipmentIssueController::class, 'update'])
            ->whereNumber('equipment_issue')
            ->name('issues.update');
        Route::patch('issues/{equipment_issue}/details', [EquipmentIssueController::class, 'updateDetails'])
            ->whereNumber('equipment_issue')
            ->name('issues.details.update');
        Route::put('issues/{equipment_issue}/assignees', [EquipmentIssueController::class, 'assign'])
            ->whereNumber('equipment_issue')
            ->name('issues.assignees.update');
        Route::patch('issues/{equipment_issue}/complete', [EquipmentIssueController::class, 'complete'])
            ->whereNumber('equipment_issue')
            ->name('issues.complete');

        Route::get('maintenance', [MaintenanceController::class, 'index'])
            ->withHead(title: 'Maintenance')
            ->name('maintenance.index');
        Route::post('maintenance-plans', [MaintenancePlanController::class, 'store'])
            ->name('maintenance-plans.store');
        Route::patch('maintenance-plans/{maintenance_plan}', [MaintenancePlanController::class, 'update'])
            ->whereNumber('maintenance_plan')
            ->name('maintenance-plans.update');
        Route::delete('maintenance-plans/{maintenance_plan}', [MaintenancePlanController::class, 'destroy'])
            ->whereNumber('maintenance_plan')
            ->name('maintenance-plans.destroy');
        Route::post('maintenance-plans/{maintenance_plan}/complete', [MaintenancePlanController::class, 'complete'])
            ->whereNumber('maintenance_plan')
            ->name('maintenance-plans.complete');

        Route::get('inventory-audits', [InventoryAuditController::class, 'index'])
            ->withHead(title: 'Inventaires physiques')
            ->name('inventory-audits.index');
        Route::post('inventory-audits', [InventoryAuditController::class, 'store'])
            ->name('inventory-audits.store');
        Route::get('inventory-audits/{inventory_audit}', [InventoryAuditController::class, 'show'])
            ->whereUlid('inventory_audit')
            ->name('inventory-audits.show');
        Route::post('inventory-audits/{inventory_audit}/scans', [InventoryAuditController::class, 'scan'])
            ->whereUlid('inventory_audit')
            ->name('inventory-audits.scans.store');
        Route::post('inventory-audits/{inventory_audit}/complete', [InventoryAuditController::class, 'complete'])
            ->whereUlid('inventory_audit')
            ->name('inventory-audits.complete');
        Route::post('inventory-audits/{inventory_audit}/cancel', [InventoryAuditController::class, 'cancel'])
            ->whereUlid('inventory_audit')
            ->name('inventory-audits.cancel');
    });
});
