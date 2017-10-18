<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->string('booking_key', 64)->nullable();
            $table->string('booking_request_hash', 64)->nullable();
            $table->unique(['company_id', 'booking_key']);
        });
        Schema::table('pickup_requests', function (Blueprint $table): void {
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
        });
        DB::table('pickup_requests')->whereNotNull('assigned_agent_id')->orderBy('id')
            ->chunkById(200, function ($pickups): void {
                foreach ($pickups as $pickup) {
                    $branch = DB::table('users')->where('id', $pickup->assigned_agent_id)
                        ->where('company_id', $pickup->company_id)->value('branch_id');
                    DB::table('pickup_requests')->where('id', $pickup->id)->update(['branch_id' => $branch]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('pickup_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('branch_id');
        });
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'booking_key']);
            $table->dropColumn(['booking_key', 'booking_request_hash']);
        });
    }
};
