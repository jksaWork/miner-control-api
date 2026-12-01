<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\MinerAssignmentController;
use App\Http\Controllers\Admin\MinerController as AdminMinerController;
use App\Http\Controllers\Customer\AuthController as CustomerAuthController;
use App\Http\Controllers\Customer\MinerController as CustomerMinerController;
use App\Http\Controllers\Customer\PoolChangeController;
use Illuminate\Support\Facades\Route;

/*
| Admin API: /api/admin/*
| API routes need an admin ACCESS token (ability "admin"): a customer token
| or a refresh token gets 403. /refresh accepts only an admin REFRESH token.
*/
Route::prefix('admin')->name('admin.')->group(function () {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('refresh', [AdminAuthController::class, 'refresh'])
        ->middleware(['auth:sanctum', 'abilities:admin-refresh', 'throttle:refresh'])
        ->name('refresh');

    Route::middleware(['auth:sanctum', 'abilities:admin'])->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');

        Route::apiResource('customers', CustomerController::class);
        Route::apiResource('miners', AdminMinerController::class);
        Route::patch('miners/{miner}/assign', [MinerAssignmentController::class, 'assign'])->name('miners.assign');
        Route::patch('miners/{miner}/unassign', [MinerAssignmentController::class, 'unassign'])->name('miners.unassign');

        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    });
});

/*
| Customer API: /api/customer/*
| API routes need a customer ACCESS token (ability "customer"). /refresh accepts
| only a customer REFRESH token. Customers only ever see their own miners.
*/
Route::prefix('customer')->name('customer.')->group(function () {
    Route::post('login', [CustomerAuthController::class, 'login'])->middleware('throttle:login')->name('login');
    Route::post('refresh', [CustomerAuthController::class, 'refresh'])
        ->middleware(['auth:sanctum', 'abilities:customer-refresh', 'throttle:refresh'])
        ->name('refresh');

    Route::middleware(['auth:sanctum', 'abilities:customer'])->group(function () {
        Route::post('logout', [CustomerAuthController::class, 'logout'])->name('logout');

        Route::get('miners', [CustomerMinerController::class, 'index'])->name('miners.index');
        Route::get('miners/{miner}', [CustomerMinerController::class, 'show'])->name('miners.show');

        Route::middleware('throttle:pool-change')->group(function () {
            Route::post('miners/{miner}/pool-change', [PoolChangeController::class, 'request'])
                ->middleware('throttle:pool-change-request') // new codes per hour and per day (config/rate_limits.php)
                ->name('pool-changes.request');
            Route::post('pool-changes/{pendingChange}/confirm', [PoolChangeController::class, 'confirm'])->name('pool-changes.confirm');
        });
    });
});
