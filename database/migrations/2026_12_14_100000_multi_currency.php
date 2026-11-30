<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multi-currency and export invoicing (Phase 14, D171–D175). The books stay in INR (paise);
     * foreign amounts are kept beside them in minor units with the rate used (rupees per unit
     * in millionths). Receivables are settled at what they were booked at (`payable_paise`,
     * `settled_paise`); the difference on a receipt is the realised exchange gain or loss.
     */
    public function up(): void
    {
        Schema::table('money_accounts', function (Blueprint $table) {
            $table->char('currency', 3)->default('INR')->after('kind');
        });

        // What a foreign-currency account moved by, in that currency (+ in, − out).
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->char('foreign_currency', 3)->nullable()->after('credit_paise');
            $table->bigInteger('foreign_minor')->nullable()->after('foreign_currency');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->char('currency', 3)->default('INR')->after('country');
        });

        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->char('currency', 3);
            $table->date('date');
            $table->unsignedBigInteger('rate_micro');
            $table->string('source', 16)->default('manual');
            $table->timestamps();

            $table->unique(['company_id', 'currency', 'date']);
        });

        // Letters of undertaking for exports without IGST (D174), one per financial year.
        Schema::create('company_luts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('arn', 32);
            $table->date('filed_on');
            $table->date('valid_from');
            $table->date('valid_to');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'valid_from']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->char('currency', 3)->default('INR')->after('place_of_supply');
            $table->unsignedBigInteger('exchange_rate_micro')->nullable()->after('currency');
            $table->string('export_option', 8)->nullable()->after('exchange_rate_micro');
            $table->foreignId('lut_id')->nullable()->after('export_option')->constrained('company_luts');
            $table->bigInteger('foreign_total_minor')->nullable()->after('total_paise');
            // What went on the client's receivable at issue, and what has come off it since.
            $table->bigInteger('payable_paise')->default(0)->after('foreign_total_minor');
            $table->bigInteger('settled_paise')->default(0)->after('payable_paise');
            $table->bigInteger('settled_minor')->default(0)->after('settled_paise');
        });

        Schema::table('quotes', function (Blueprint $table) {
            $table->char('currency', 3)->default('INR')->after('place_of_supply');
            $table->unsignedBigInteger('exchange_rate_micro')->nullable()->after('currency');
            $table->bigInteger('foreign_total_minor')->nullable()->after('total_paise');
        });

        Schema::table('billing_lines', function (Blueprint $table) {
            $table->bigInteger('foreign_unit_minor')->nullable()->after('unit_paise');
            $table->bigInteger('foreign_taxable_minor')->nullable()->after('taxable_paise');
        });

        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->bigInteger('foreign_minor')->nullable()->after('tds_paise');
            $table->unsignedBigInteger('exchange_rate_micro')->nullable()->after('foreign_minor');
            $table->bigInteger('settled_paise')->default(0)->after('exchange_rate_micro');
            $table->bigInteger('fx_paise')->default(0)->after('settled_paise');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->bigInteger('foreign_total_minor')->nullable()->after('total_paise');
            $table->bigInteger('settled_paise')->default(0)->after('foreign_total_minor');
        });

        Schema::table('invoice_write_offs', function (Blueprint $table) {
            $table->bigInteger('foreign_minor')->nullable()->after('amount_paise');
            $table->bigInteger('settled_paise')->default(0)->after('foreign_minor');
        });

        Schema::create('gst_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->date('received_on');
            $table->bigInteger('amount_paise');
            $table->foreignId('money_account_id')->constrained();
            $table->string('reference', 64)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'received_on']);
        });

        Schema::create('fx_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->date('converted_on');
            $table->foreignId('from_account_id')->constrained('money_accounts');
            $table->foreignId('to_account_id')->constrained('money_accounts');
            $table->bigInteger('foreign_minor');
            $table->bigInteger('amount_paise');
            $table->bigInteger('carrying_paise');
            $table->bigInteger('fx_paise');
            $table->string('reference', 64)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'converted_on']);
        });

        // Year-end restatement of open foreign balances (D175), reversed the next day.
        Schema::create('fx_revaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->date('revalued_on');
            $table->date('reversed_on');
            $table->bigInteger('net_paise');
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'revalued_on']);
        });

        Schema::create('fx_revaluation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('fx_revaluation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained();
            $table->foreignId('money_account_id')->nullable()->constrained();
            $table->char('currency', 3);
            $table->bigInteger('foreign_minor');
            $table->unsignedBigInteger('rate_micro');
            $table->bigInteger('carrying_paise');
            $table->bigInteger('adjustment_paise');
            $table->timestamps();
        });

        // Existing INR invoices: everything owed went on the receivable; every settlement came off at face value.
        DB::table('invoices')->where('status', 'issued')->update([
            'payable_paise' => DB::raw('total_paise'),
            'settled_paise' => DB::raw('received_paise + tds_paise + credited_paise + written_off_paise'),
        ]);
        DB::table('invoice_payments')->update(['settled_paise' => DB::raw('amount_paise + tds_paise')]);
        DB::table('credit_notes')->update(['settled_paise' => DB::raw('total_paise')]);
        DB::table('invoice_write_offs')->update(['settled_paise' => DB::raw('amount_paise')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_revaluation_lines');
        Schema::dropIfExists('fx_revaluations');
        Schema::dropIfExists('fx_conversions');
        Schema::dropIfExists('gst_refunds');

        Schema::table('invoice_write_offs', fn (Blueprint $t) => $t->dropColumn(['foreign_minor', 'settled_paise']));
        Schema::table('credit_notes', fn (Blueprint $t) => $t->dropColumn(['foreign_total_minor', 'settled_paise']));
        Schema::table('invoice_payments', fn (Blueprint $t) => $t->dropColumn(['foreign_minor', 'exchange_rate_micro', 'settled_paise', 'fx_paise']));
        Schema::table('billing_lines', fn (Blueprint $t) => $t->dropColumn(['foreign_unit_minor', 'foreign_taxable_minor']));
        Schema::table('quotes', fn (Blueprint $t) => $t->dropColumn(['currency', 'exchange_rate_micro', 'foreign_total_minor']));
        Schema::table('invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('lut_id');
            $t->dropColumn(['currency', 'exchange_rate_micro', 'export_option', 'foreign_total_minor', 'payable_paise', 'settled_paise', 'settled_minor']);
        });
        Schema::dropIfExists('company_luts');
        Schema::dropIfExists('exchange_rates');
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn('currency'));
        Schema::table('journal_lines', fn (Blueprint $t) => $t->dropColumn(['foreign_currency', 'foreign_minor']));
        Schema::table('money_accounts', fn (Blueprint $t) => $t->dropColumn('currency'));
    }
};
