<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('shipment_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('tracking_event_id')->nullable()->unique()->constrained('shipment_tracking_events')->restrictOnDelete();
            $table->string('kind', 40);
            $table->tinyInteger('quantity_delta');
            $table->string('notes', 255)->nullable();
            $table->timestamp('occurred_at');
            $table->index(['company_id', 'branch_id', 'occurred_at']);
            $table->index(['shipment_id', 'branch_id', 'id']);
        });

        DB::table('manifest_shipments')->where('status', 'loaded')->whereIn('manifest_id', DB::table('manifests')->where('status', 'received')->select('id'))
            ->update(['status' => 'received']);

        DB::table('shipments')->join('hubs', 'hubs.id', '=', 'shipments.current_hub_id')
            ->whereNull('shipments.deleted_at')->whereNotNull('hubs.branch_id')
            ->whereColumn('shipments.company_id', 'hubs.company_id')
            ->where(fn ($query) => $query->whereIn('shipments.status', ['picked_up', 'received_at_hub', 'sorted', 'bagged', 'damaged'])
                ->orWhere(fn ($booked) => $booked->where('shipments.status', 'booked')->whereNotNull('shipments.currency')))
            ->select('shipments.id', 'shipments.company_id', 'hubs.branch_id')
            ->chunkById(200, function ($shipments): void {
                DB::table('parcel_movements')->insert($shipments->map(fn ($shipment) => [
                    'company_id' => $shipment->company_id, 'branch_id' => $shipment->branch_id,
                    'shipment_id' => $shipment->id, 'kind' => 'opening_balance', 'quantity_delta' => 1,
                    'notes' => 'Custody recorded when the movement ledger was installed', 'occurred_at' => now(),
                ])->all());
            }, 'shipments.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_movements');
    }
};
