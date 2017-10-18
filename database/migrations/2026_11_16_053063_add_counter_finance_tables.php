<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ledger_accounts', 'journal_entries'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('counter_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            });
        }
        Schema::table('payments', fn (Blueprint $table) => $table->boolean('counter_cash')->default(false));
        DB::table('payments')->whereNotNull('branch_id')->where('payment_method', 'cash')->update(['counter_cash' => true]);

        Schema::create('courier_suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('email', 120)->nullable();
            $table->string('phone', 50)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });
        Schema::create('courier_purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('courier_suppliers')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->string('reference', 80);
            $table->string('description');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 12, 2);
            $table->decimal('total_amount', 12, 2);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->date('purchase_date');
            $table->string('currency', 3);
            $table->string('request_hash', 64);
            $table->timestamps();
            $table->unique(['company_id', 'supplier_id', 'reference'], 'courier_supplier_purchase_ref');
            $table->index(['company_id', 'branch_id', 'purchase_date']);
        });
        Schema::create('courier_purchase_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_id')->constrained('courier_purchases')->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 32);
            $table->string('method_label', 80);
            $table->boolean('is_cash')->default(false);
            $table->string('reference', 100)->nullable();
            $table->string('reference_key', 64)->nullable()->unique();
            $table->string('payment_key', 64)->unique();
            $table->string('request_hash', 64);
            $table->string('currency', 3);
            $table->timestamps();
            $table->index(['company_id', 'branch_id', 'created_at']);
        });
        Schema::table('expenses', function (Blueprint $table): void {
            $table->string('counter_currency', 3)->nullable();
            $table->string('counter_method', 32)->nullable();
            $table->boolean('counter_cash')->default(false);
            $table->string('counter_method_label', 80)->nullable();
            $table->string('counter_reference', 100)->nullable();
            $table->string('counter_key', 64)->nullable()->unique();
            $table->string('counter_request', 64)->nullable();
        });
        Schema::create('counter_closings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->date('closing_date');
            $table->string('currency', 3);
            $table->decimal('opening_cash', 12, 2)->default(0);
            $table->decimal('expected_cash', 12, 2);
            $table->decimal('counted_cash', 12, 2);
            $table->decimal('difference', 12, 2);
            $table->json('tender_totals');
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
            $table->unique(['company_id', 'branch_id', 'closing_date', 'currency'], 'counter_closings_per_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counter_closings');
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('counter_cash'));
        foreach (['ledger_accounts', 'journal_entries'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('counter_branch_id'));
        }
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropUnique(['counter_key']);
            $table->dropColumn(['counter_currency', 'counter_method', 'counter_cash', 'counter_method_label', 'counter_reference', 'counter_key', 'counter_request']);
        });
        Schema::dropIfExists('courier_purchase_payments');
        Schema::dropIfExists('courier_purchases');
        Schema::dropIfExists('courier_suppliers');
    }
};
