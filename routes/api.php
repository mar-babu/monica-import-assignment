<?php

use App\Domains\Settings\ManageUsers\Api\Controllers\UserController;
use App\Domains\Vault\ManageImports\Api\Controllers\ImportController;
use App\Domains\Vault\ManageVault\Api\Controllers\VaultController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the bootstrap/app.php file and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->name('api.')->group(function () {
    // users
    Route::get('user', [UserController::class, 'user']);
    Route::apiResource('users', UserController::class)->only(['index', 'show']);

    // vaults
    Route::apiResource('vaults', VaultController::class);

    // imports (vault-scoped)
    Route::prefix('vaults/{vault}')->group(function () {
        Route::post('imports', [ImportController::class, 'store'])->name('vaults.imports.store');
        Route::get('imports', [ImportController::class, 'index'])->name('vaults.imports.index');
        Route::get('imports/{importJob}', [ImportController::class, 'show'])->name('vaults.imports.show');
        Route::post('imports/{importJob}/cancel', [ImportController::class, 'cancel'])->name('vaults.imports.cancel');
        Route::get('imports/{importJob}/errors', [ImportController::class, 'errors'])->name('vaults.imports.errors');
        Route::get('imports/{importJob}/errors.csv', [ImportController::class, 'errorsCsv'])->name('vaults.imports.errors.csv');
    });
});
