<?php

namespace App\Services;

use App\Models\ParcelMovement;
use App\Models\Shipment;
use App\Models\ShipmentTrackingEvent;

class ParcelMovementService
{
    public function record(Shipment $shipment, ShipmentTrackingEvent $event, bool $counterIntake = false): void
    {
        $branch = $shipment->currentHub?->branch_id ?? $shipment->branch_id;
        if (! $branch) {
            return;
        }

        $kind = $counterIntake ? 'counter_intake' : $event->status;
        $effect = match ($kind) {
            'counter_intake', 'received_at_hub' => 1,
            'in_transit', 'out_for_delivery', 'missing', 'cancelled', 'delivered', 'rto_in_transit', 'rto_delivered' => -1,
            default => 0,
        };
        $held = ParcelMovement::where('company_id', $shipment->company_id)->where('shipment_id', $shipment->id)
            ->where('branch_id', $branch)->sum('quantity_delta') > 0;
        $delta = $effect > 0 && ! $held ? 1 : ($effect < 0 && $held ? -1 : 0);

        ParcelMovement::create([
            'company_id' => $shipment->company_id, 'branch_id' => $branch, 'shipment_id' => $shipment->id,
            'employee_id' => $event->user_id, 'tracking_event_id' => $event->id, 'kind' => $kind,
            'quantity_delta' => $delta, 'notes' => $kind === 'missing' || $kind === 'damaged' ? $event->description : null,
            'occurred_at' => $event->event_time,
        ]);
    }
}
