<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invoicing (Phase 13, D165–D170): clients, quotes, GST tax invoices with their lines,
     * receipts, credit notes and write-offs, recurring invoices, and each company's invoice
     * settings. Issued invoices post to a receivable account per client (`accounts.client_id`).
     */
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('name', 160);
            $table->string('legal_name', 160)->nullable();
            $table->string('kind', 16)->default('unregistered');
            $table->text('gstin')->nullable();
            $table->string('gstin_index', 64)->nullable();
            $table->char('state_code', 2)->nullable();
            $table->string('country', 64)->nullable();
            $table->text('billing_address')->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->text('email')->nullable();
            $table->text('cc_emails')->nullable();
            $table->text('phone')->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'name']);
            $table->index(['company_id', 'gstin_index']);
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('client_id')->nullable()->after('category_id')->constrained();
        });

        Schema::create('invoice_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained();
            $table->unsignedSmallInteger('payment_terms_days')->default(15);
            $table->text('footer')->nullable();
            $table->text('bank_details')->nullable();
            $table->string('upi_vpa', 64)->nullable();
            $table->string('signatory', 120)->nullable();
            $table->boolean('reminders_enabled')->default(true);
            $table->string('reminder_days', 64)->default('-3,0,7,14,30');
            $table->foreignId('receipts_account_id')->nullable()->constrained('money_accounts');
            $table->string('razorpay_key_id', 64)->nullable();
            $table->text('razorpay_key_secret')->nullable();
            $table->text('razorpay_webhook_secret')->nullable();
            $table->string('webhook_token', 40)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->string('number', 20);
            $table->string('status', 16)->default('draft');
            $table->date('issue_date');
            $table->date('valid_until')->nullable();
            $table->string('supply', 8);
            $table->char('place_of_supply', 2)->nullable();
            $table->foreignId('category_id')->nullable()->constrained();
            $table->foreignId('project_id')->nullable()->constrained();
            $table->foreignId('brought_in_by')->nullable()->constrained('partners');
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->bigInteger('subtotal_paise')->default(0);
            $table->bigInteger('cgst_paise')->default(0);
            $table->bigInteger('sgst_paise')->default(0);
            $table->bigInteger('igst_paise')->default(0);
            $table->bigInteger('total_paise')->default(0);
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'issue_date']);
        });

        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->string('name', 120);
            $table->string('frequency', 16);
            $table->date('next_issue_on');
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->boolean('auto_send')->default(false);
            $table->boolean('active')->default(true);
            $table->foreignId('category_id')->constrained();
            $table->foreignId('project_id')->nullable()->constrained();
            $table->foreignId('brought_in_by')->nullable()->constrained('partners');
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->bigInteger('subtotal_paise')->default(0);
            $table->bigInteger('cgst_paise')->default(0);
            $table->bigInteger('sgst_paise')->default(0);
            $table->bigInteger('igst_paise')->default(0);
            $table->bigInteger('total_paise')->default(0);
            $table->date('last_issued_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'active', 'next_issue_on']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('client_id')->constrained();
            $table->string('number', 20)->nullable();
            $table->string('status', 16)->default('draft');
            $table->date('issue_date');
            $table->date('due_date');
            $table->string('supply', 8);
            $table->char('place_of_supply', 2)->nullable();
            $table->foreignId('category_id')->constrained();
            $table->foreignId('project_id')->nullable()->constrained();
            $table->foreignId('brought_in_by')->nullable()->constrained('partners');
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->bigInteger('subtotal_paise')->default(0);
            $table->bigInteger('cgst_paise')->default(0);
            $table->bigInteger('sgst_paise')->default(0);
            $table->bigInteger('igst_paise')->default(0);
            $table->bigInteger('total_paise')->default(0);
            $table->bigInteger('received_paise')->default(0);
            $table->bigInteger('tds_paise')->default(0);
            $table->bigInteger('credited_paise')->default(0);
            $table->bigInteger('written_off_paise')->default(0);
            $table->foreignId('quote_id')->nullable()->constrained();
            $table->foreignId('recurring_invoice_id')->nullable()->constrained();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->string('payment_link_id', 64)->nullable();
            $table->string('payment_link_url', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_reminder_at')->nullable();
            $table->unsignedTinyInteger('reminders_sent')->default(0);
            $table->foreignId('issued_by')->nullable()->constrained('users');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'issue_date']);
            $table->index(['company_id', 'status', 'due_date']);
        });

        Schema::table('quotes', function (Blueprint $table) {
            $table->foreign('invoice_id')->references('id')->on('invoices');
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('invoice_id')->constrained();
            $table->string('number', 20);
            $table->date('issued_on');
            $table->string('reason', 160);
            $table->bigInteger('subtotal_paise');
            $table->bigInteger('cgst_paise')->default(0);
            $table->bigInteger('sgst_paise')->default(0);
            $table->bigInteger('igst_paise')->default(0);
            $table->bigInteger('total_paise');
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'issued_on']);
        });

        Schema::create('billing_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->morphs('lineable');
            $table->unsignedSmallInteger('position')->default(0);
            // A credit note's line points at the invoice line it credits.
            $table->unsignedBigInteger('source_line_id')->nullable()->index();
            $table->string('description', 255);
            $table->string('hsn_sac', 8)->nullable();
            $table->string('unit', 8)->nullable();
            $table->bigInteger('quantity_milli');
            $table->bigInteger('unit_paise');
            $table->unsignedInteger('rate_bps')->default(0);
            $table->bigInteger('taxable_paise');
            $table->bigInteger('cgst_paise')->default(0);
            $table->bigInteger('sgst_paise')->default(0);
            $table->bigInteger('igst_paise')->default(0);
            $table->timestamps();
        });

        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('invoice_id')->constrained();
            $table->date('received_on');
            $table->bigInteger('amount_paise');
            $table->bigInteger('tds_paise')->default(0);
            $table->string('tds_section', 24)->nullable();
            $table->foreignId('money_account_id')->constrained();
            $table->string('method', 16);
            $table->string('reference', 64)->nullable();
            $table->string('gateway_payment_id', 64)->nullable()->unique();
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'received_on']);
        });

        Schema::create('invoice_write_offs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('invoice_id')->constrained();
            $table->date('written_off_on');
            $table->bigInteger('amount_paise');
            $table->string('reason', 160);
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'written_off_on']);
        });

        Schema::create('invoice_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('invoice_id')->constrained();
            $table->smallInteger('offset_days');
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['invoice_id', 'offset_days']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_reminders');
        Schema::dropIfExists('invoice_write_offs');
        Schema::dropIfExists('invoice_payments');
        Schema::dropIfExists('billing_lines');
        Schema::dropIfExists('credit_notes');
        Schema::table('quotes', fn (Blueprint $table) => $table->dropForeign(['invoice_id']));
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('recurring_invoices');
        Schema::dropIfExists('quotes');
        Schema::dropIfExists('invoice_settings');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
        });
        Schema::dropIfExists('clients');
    }
};
