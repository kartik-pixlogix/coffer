<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bank import and reconciliation (Phase 15, D176–D180): imported statements and their lines,
     * matching rules, and reconciliations that lock a money account up to a date.
     */
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('money_account_id')->constrained();
            $table->string('file_name', 160);
            $table->string('bank', 40)->default('Other');
            $table->string('status', 12)->default('draft');
            // The file's rows (encrypted) until it is imported, and the column layout chosen.
            $table->longText('rows')->nullable();
            $table->text('layout')->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->bigInteger('closing_paise')->nullable();
            $table->unsignedInteger('lines_count')->default(0);
            $table->unsignedInteger('duplicates_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'money_account_id']);
        });

        Schema::create('bank_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('money_account_id')->nullable()->constrained();
            $table->string('name', 80);
            $table->string('contains', 80);
            $table->string('direction', 4)->default('any');
            $table->string('action', 8);
            $table->foreignId('category_id')->nullable()->constrained();
            $table->foreignId('partner_id')->nullable()->constrained();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'active']);
        });

        Schema::create('bank_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('money_account_id')->constrained();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->date('value_date')->nullable();
            $table->text('narration');
            $table->text('reference')->nullable();
            // Money in is positive, out negative.
            $table->bigInteger('amount_paise');
            $table->bigInteger('balance_paise')->nullable();
            $table->string('fingerprint', 64);
            $table->string('status', 12)->default('unmatched');
            $table->foreignId('journal_entry_id')->nullable()->constrained();
            $table->nullableMorphs('record');
            $table->foreignId('bank_rule_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('matched_by')->nullable()->constrained('users');
            $table->timestamp('matched_at')->nullable();
            $table->timestamps();

            $table->unique(['money_account_id', 'fingerprint']);
            $table->index(['company_id', 'money_account_id', 'date']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('money_account_id')->constrained();
            $table->date('reconciled_to');
            $table->bigInteger('statement_paise');
            $table->bigInteger('book_paise');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'money_account_id', 'reconciled_to'], 'bank_reconciliations_account_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('bank_lines');
        Schema::dropIfExists('bank_rules');
        Schema::dropIfExists('bank_statements');
    }
};
