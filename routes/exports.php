<?php

use App\Http\Controllers\ExportsController;
use App\Http\Controllers\ReferralController;
use Illuminate\Support\Facades\Route;

/*
| Exports for the accountant (Phase 16, D182–D184) and CA referral links.
*/

Route::middleware(['auth', 'verified', 'company', 'page:exports'])->prefix('exports')->group(function () {
    Route::get('/', [ExportsController::class, 'index'])->name('exports.index');
    Route::get('year-end/{fiscalYear}', [ExportsController::class, 'pack'])->middleware('throttle:6,1')->name('exports.pack');
    Route::get('{format}', [ExportsController::class, 'download'])->middleware('throttle:20,1')->name('exports.download');
});

// A CA's referral link: remembers who sent the visitor for 30 days, then on to sign-up (D184).
Route::get('r/{code}', ReferralController::class)->middleware('throttle:30,1')->name('referrals.show');
