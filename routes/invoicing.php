<?php

use App\Http\Controllers\Invoicing\ClientsController;
use App\Http\Controllers\Invoicing\ExchangeRatesController;
use App\Http\Controllers\Invoicing\InvoicesController;
use App\Http\Controllers\Invoicing\InvoiceSettlementsController;
use App\Http\Controllers\Invoicing\QuotesController;
use App\Http\Controllers\Invoicing\RazorpayWebhookController;
use App\Http\Controllers\Invoicing\ReceivablesController;
use App\Http\Controllers\Invoicing\RecurringInvoicesController;
use Illuminate\Support\Facades\Route;

// Invoicing (Phase 13, D165–D170): the Invoices page permission; changes need "Create, issue and
// send invoices and quotes"; credit notes and write-offs need "Issue credit notes and write off".
Route::middleware(['auth', 'verified', 'company', 'page:invoices'])->group(function () {
    // The editor's ECB rate (D171).
    Route::get('exchange-rates', [ExchangeRatesController::class, 'show'])->middleware('throttle:30,1')->name('exchange-rates.show');

    Route::prefix('invoices')->group(function () {
        Route::get('/', [InvoicesController::class, 'index'])->name('invoices.index');
        Route::get('create', [InvoicesController::class, 'create'])->name('invoices.create');
        Route::post('/', [InvoicesController::class, 'store'])->middleware('throttle:60,1')->name('invoices.store');
        Route::get('{invoice}', [InvoicesController::class, 'show'])->name('invoices.show');
        Route::get('{invoice}/edit', [InvoicesController::class, 'edit'])->name('invoices.edit');
        Route::put('{invoice}', [InvoicesController::class, 'update'])->name('invoices.update');
        Route::delete('{invoice}', [InvoicesController::class, 'destroy'])->name('invoices.destroy');
        Route::post('{invoice}/issue', [InvoicesController::class, 'issue'])->middleware('throttle:60,1')->name('invoices.issue');
        Route::post('{invoice}/duplicate', [InvoicesController::class, 'duplicate'])->name('invoices.duplicate');
        Route::get('{invoice}/pdf', [InvoicesController::class, 'pdf'])->middleware('throttle:30,1')->name('invoices.pdf');
        Route::post('{invoice}/send', [InvoicesController::class, 'send'])->middleware('throttle:20,1')->name('invoices.send');
        Route::post('{invoice}/payment-link', [InvoicesController::class, 'paymentLink'])->middleware('throttle:20,1')->name('invoices.payment-link');
        Route::post('{invoice}/payments', [InvoiceSettlementsController::class, 'storePayment'])->middleware('throttle:60,1')->name('invoices.payments.store');
        Route::delete('{invoice}/payments/{payment}', [InvoiceSettlementsController::class, 'destroyPayment'])->name('invoices.payments.destroy');
        Route::post('{invoice}/credit-notes', [InvoiceSettlementsController::class, 'storeCreditNote'])->middleware('throttle:30,1')->name('invoices.credit-notes.store');
        Route::get('{invoice}/credit-notes/{creditNote}/pdf', [InvoiceSettlementsController::class, 'creditNotePdf'])->middleware('throttle:30,1')->name('invoices.credit-notes.pdf');
        Route::post('{invoice}/write-offs', [InvoiceSettlementsController::class, 'storeWriteOff'])->middleware('throttle:30,1')->name('invoices.write-offs.store');
        Route::delete('{invoice}/write-offs/{writeOff}', [InvoiceSettlementsController::class, 'destroyWriteOff'])->name('invoices.write-offs.destroy');
    });

    Route::prefix('quotes')->group(function () {
        Route::get('create', [QuotesController::class, 'create'])->name('quotes.create');
        Route::post('/', [QuotesController::class, 'store'])->middleware('throttle:60,1')->name('quotes.store');
        Route::get('{quote}', [QuotesController::class, 'show'])->name('quotes.show');
        Route::get('{quote}/edit', [QuotesController::class, 'edit'])->name('quotes.edit');
        Route::put('{quote}', [QuotesController::class, 'update'])->name('quotes.update');
        Route::delete('{quote}', [QuotesController::class, 'destroy'])->name('quotes.destroy');
        Route::post('{quote}/status', [QuotesController::class, 'status'])->name('quotes.status');
        Route::post('{quote}/convert', [QuotesController::class, 'convert'])->name('quotes.convert');
        Route::get('{quote}/pdf', [QuotesController::class, 'pdf'])->middleware('throttle:30,1')->name('quotes.pdf');
        Route::post('{quote}/send', [QuotesController::class, 'send'])->middleware('throttle:20,1')->name('quotes.send');
    });

    Route::prefix('recurring-invoices')->group(function () {
        Route::get('create', [RecurringInvoicesController::class, 'create'])->name('recurring.create');
        Route::post('/', [RecurringInvoicesController::class, 'store'])->middleware('throttle:60,1')->name('recurring.store');
        Route::get('{recurring}/edit', [RecurringInvoicesController::class, 'edit'])->name('recurring.edit');
        Route::put('{recurring}', [RecurringInvoicesController::class, 'update'])->name('recurring.update');
        Route::post('{recurring}/toggle', [RecurringInvoicesController::class, 'toggle'])->name('recurring.toggle');
        Route::delete('{recurring}', [RecurringInvoicesController::class, 'destroy'])->name('recurring.destroy');
    });

    Route::prefix('clients')->group(function () {
        Route::get('/', [ClientsController::class, 'index'])->name('clients.index');
        Route::post('/', [ClientsController::class, 'store'])->middleware('throttle:60,1')->name('clients.store');
        Route::put('{client}', [ClientsController::class, 'update'])->name('clients.update');
        Route::delete('{client}', [ClientsController::class, 'destroy'])->name('clients.destroy');
    });
});

// Receivables (D169): its own page permission.
Route::middleware(['auth', 'verified', 'company', 'page:receivables'])->prefix('receivables')->group(function () {
    Route::get('/', [ReceivablesController::class, 'index'])->name('receivables.index');
    Route::get('export', [ReceivablesController::class, 'export'])->middleware('throttle:20,1')->name('receivables.export');
});

// Razorpay webhooks (D169): no session; the company comes from the token, the signature proves it.
Route::post('webhooks/razorpay/{token}', RazorpayWebhookController::class)->middleware('throttle:120,1')->name('webhooks.razorpay');
