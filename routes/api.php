<?php

use App\Http\Controllers\Api\V1\BankLineController;
use App\Http\Controllers\Api\V1\ExchangeRateController;
use App\Http\Controllers\Api\V1\ReadController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Middleware\AuthenticateIntegration;
use Illuminate\Support\Facades\Route;

// REST API for external services (docs/api.md). Integration tokens only:
// Settings → Integrations.
Route::prefix('v1')->name('api.v1.')->middleware(['auth:sanctum', AuthenticateIntegration::class, 'throttle:integration-api'])->group(function () {
    $any = AuthenticateIntegration::class.':read,bank_lines,transactions.draft,transactions.post';
    $read = AuthenticateIntegration::class.':read';

    Route::get('me', [ReadController::class, 'me'])->name('me');
    Route::get('entities', [ReadController::class, 'entities'])->middleware($any)->name('entities');
    Route::get('accounts', [ReadController::class, 'accounts'])->middleware($any)->name('accounts');
    Route::get('categories', [ReadController::class, 'categories'])->middleware($any)->name('categories');
    Route::get('balances', [ReadController::class, 'balances'])->middleware($read)->name('balances');
    Route::get('transactions', [ReadController::class, 'transactions'])->middleware($read)->name('transactions.index');
    Route::get('pnl', [ReadController::class, 'pnl'])->middleware($read)->name('pnl');

    Route::post('bank-lines', [BankLineController::class, 'store'])->middleware(AuthenticateIntegration::class.':bank_lines')->name('bank-lines.store');
    Route::post('transactions', [TransactionController::class, 'store'])->middleware(AuthenticateIntegration::class.':transactions.draft,transactions.post')->name('transactions.store');
    Route::post('exchange-rates', [ExchangeRateController::class, 'store'])->middleware(AuthenticateIntegration::class.':exchange_rates')->name('exchange-rates.store');
});
