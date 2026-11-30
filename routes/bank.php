<?php

use App\Http\Controllers\BankController;
use Illuminate\Support\Facades\Route;

/*
| Bank import and reconciliation (Phase 15, D176–D180). Seeing it needs the Bank page;
| importing, matching, rules and reconciling need "Import and reconcile bank statements".
*/

Route::middleware(['auth', 'verified', 'company', 'page:bank'])->prefix('bank')->group(function () {
    Route::get('/', [BankController::class, 'index'])->name('bank.index');
    Route::post('imports', [BankController::class, 'upload'])->middleware('throttle:20,1')->name('bank.imports.store');
    Route::get('imports/{statement}', [BankController::class, 'review'])->name('bank.imports.show');
    Route::put('imports/{statement}', [BankController::class, 'map'])->name('bank.imports.update');
    Route::post('imports/{statement}/commit', [BankController::class, 'import'])->middleware('throttle:20,1')->name('bank.imports.commit');
    Route::delete('imports/{statement}', [BankController::class, 'discard'])->name('bank.imports.destroy');
    Route::post('lines/{line}', [BankController::class, 'act'])->middleware('throttle:120,1')->name('bank.lines.update');
    Route::post('rules', [BankController::class, 'storeRule'])->middleware('throttle:30,1')->name('bank.rules.store');
    Route::put('rules/{rule}', [BankController::class, 'updateRule'])->name('bank.rules.update');
    Route::delete('rules/{rule}', [BankController::class, 'destroyRule'])->name('bank.rules.destroy');
    Route::delete('reconciliations/{reconciliation}', [BankController::class, 'undoReconciliation'])->name('bank.reconciliations.destroy');
    Route::get('{moneyAccount}', [BankController::class, 'show'])->name('bank.show');
    Route::post('{moneyAccount}/apply-rules', [BankController::class, 'applyRules'])->middleware('throttle:10,1')->name('bank.apply-rules');
    Route::post('{moneyAccount}/reconcile', [BankController::class, 'reconcile'])->middleware('throttle:20,1')->name('bank.reconcile');
});
