<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('counter_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('users')->restrictOnDelete();
            $table->string('event', 80);
            $table->json('details');
            $table->timestamp('created_at');
            $table->index(['company_id', 'created_at']);
        });
        Schema::table('shipments', function (Blueprint $table): void {
            $table->string('sender_country', 80)->nullable();
            $table->string('receiver_country', 80)->nullable();
            $table->string('currency', 3)->nullable();
        });
        Schema::table('invoices', function (Blueprint $table): void {
            $table->foreignId('counter_shipment_id')->nullable()->unique()->constrained('shipments')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('counter_key', 64)->nullable()->unique();
            $table->string('counter_request', 64)->nullable();
            $table->string('currency', 3)->nullable();
            $table->json('counter_details')->nullable();
            $table->index(['company_id', 'branch_id', 'invoice_date']);
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->string('counter_reference', 64)->nullable()->unique();
            $table->string('counter_request', 64)->nullable();
            $table->string('method_label')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counter_audit_logs');
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropUnique(['reverses_id']);
            $table->dropUnique(['counter_reference']);
            $table->dropConstrainedForeignId('reverses_id');
            $table->dropConstrainedForeignId('employee_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn(['counter_reference', 'counter_request', 'method_label']);
        });
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'branch_id', 'invoice_date']);
            $table->dropUnique(['counter_shipment_id']);
            $table->dropUnique(['counter_key']);
            $table->dropConstrainedForeignId('counter_shipment_id');
            $table->dropConstrainedForeignId('employee_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn(['counter_key', 'counter_request', 'currency', 'counter_details']);
        });
        Schema::table('shipments', fn (Blueprint $table) => $table->dropColumn(['sender_country', 'receiver_country', 'currency']));
    }
};
