<?php

use App\Http\Controllers\ComplianceController;
use Illuminate\Support\Facades\Route;

/*
| Compliance calendar and partner statements (Phase 17, D185–D188).
*/

Route::middleware(['auth', 'verified', 'company', 'page:compliance'])->prefix('compliance')->group(function () {
    Route::get('/', [ComplianceController::class, 'index'])->name('compliance.index');
    Route::post('{item}/done', [ComplianceController::class, 'done'])->middleware('throttle:60,1')->name('compliance.done');
    Route::post('{item}/undo', [ComplianceController::class, 'undo'])->middleware('throttle:60,1')->name('compliance.undo');
});

Route::middleware(['auth', 'verified', 'company', 'page:capital_accounts'])->group(function () {
    Route::get('partners/{partner}/statement', [ComplianceController::class, 'statement'])->middleware('throttle:30,1')->name('partners.statement');
});
