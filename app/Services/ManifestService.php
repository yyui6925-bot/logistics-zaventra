<?php

namespace App\Services;

use App\Models\Hub;
use App\Models\Manifest;
use App\Models\Shipment;
use App\Models\ShipmentBag;
use Illuminate\Support\Facades\DB;

class ManifestService
{
    public function __construct(
        protected ShipmentTrackingService $trackingService
    ) {}

    /**
     * Create manifest with bags and direct shipments.
     */
    public function createManifest(
        int $companyId,
        int $sourceHubId,
        int $destinationHubId,
        ?int $vehicleId = null,
        ?int $driverId = null,
        array $shipmentIds = [],
        ?string $remarks = null
    ): Manifest {
        return DB::transaction(function () use ($companyId, $sourceHubId, $destinationHubId, $vehicleId, $driverId, $shipmentIds, $remarks) {
            $manifestNumber = 'MNF-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $manifest = Manifest::create([
                'company_id' => $companyId,
                'manifest_number' => $manifestNumber,
                'source_hub_id' => $sourceHubId,
                'destination_hub_id' => $destinationHubId,
                'vehicle_id' => $vehicleId,
                'driver_id' => $driverId,
                'status' => 'draft',
                'remarks' => $remarks,
            ]);

            $totalWeight = 0.0;
            $totalCount = 0;

            if (! empty($shipmentIds)) {
                $shipments = Shipment::where('company_id', $companyId)->whereIn('id', $shipmentIds)->lockForUpdate()->get();
                abort_unless($shipments->count() === count($shipmentIds), 422);
                abort_if($shipments->contains(fn (Shipment $shipment) => $shipment->current_hub_id !== $sourceHubId
                    || ! in_array($shipment->status, ['received_at_hub', 'sorted', 'bagged', 'booked'], true)), 409);
                foreach ($shipments as $shipment) {
                    $manifest->shipments()->attach($shipment->id, ['status' => 'loaded']);
                    $totalWeight += (float) $shipment->chargeable_weight;
                    $totalCount++;
                }
            }

            $manifest->total_shipments = $totalCount;
            $manifest->total_weight = round($totalWeight, 2);
            $manifest->save();

            return $manifest;
        }, 5);
    }

    /**
     * Dispatch manifest for inter-hub transit.
     */
    public function dispatch(Manifest $manifest, ?int $userId = null): Manifest
    {
        return DB::transaction(function () use ($manifest, $userId) {
            $manifest = Manifest::lockForUpdate()->findOrFail($manifest->id);
            abort_unless($manifest->status === 'draft', 409);
            $manifest->status = 'dispatched';
            $manifest->dispatched_at = now();
            $manifest->save();

            $sourceHub = Hub::find($manifest->source_hub_id);
            $destHub = Hub::find($manifest->destination_hub_id);

            foreach ($manifest->shipments()->withoutGlobalScope('workspace_access')->where('shipments.company_id', $manifest->company_id)->lockForUpdate()->get() as $shipment) {
                abort_if($shipment->current_hub_id !== $manifest->source_hub_id || ! in_array($shipment->status, ['received_at_hub', 'sorted', 'bagged', 'booked'], true), 409);
                $this->trackingService->updateStatus(
                    shipment: $shipment,
                    newStatus: 'in_transit',
                    statusTitle: 'In Transit',
                    location: "En route to {$destHub->name}",
                    description: "Dispatched from {$sourceHub->name} on Manifest {$manifest->manifest_number}",
                    userId: $userId
                );
            }

            return $manifest;
        }, 5);
    }

    /**
     * Receive manifest at destination hub.
     */
    public function receive(Manifest $manifest, ?int $userId = null): Manifest
    {
        return $this->receiveParcels($manifest, null, $userId);
    }

    public function receiveOne(Manifest $manifest, int $shipmentId, ?int $userId = null): Manifest
    {
        return $this->receiveParcels($manifest, $shipmentId, $userId);
    }

    private function receiveParcels(Manifest $manifest, ?int $shipmentId, ?int $userId): Manifest
    {
        return DB::transaction(function () use ($manifest, $shipmentId, $userId): Manifest {
            $manifest = Manifest::lockForUpdate()->findOrFail($manifest->id);
            abort_unless($manifest->status === 'dispatched' || ($shipmentId && $manifest->status === 'received'), 409);
            $destination = $manifest->destinationHub;
            $parcels = $manifest->shipments()->withoutGlobalScope('workspace_access')->where('shipments.company_id', $manifest->company_id)
                ->when($shipmentId, fn ($query) => $query->where('shipments.id', $shipmentId))->lockForUpdate()->get();
            abort_if($shipmentId && $parcels->isEmpty(), 404);

            foreach ($parcels as $parcel) {
                if ($parcel->pivot->status === 'received') {
                    continue;
                }
                abort_unless($parcel->status === 'in_transit' && $parcel->current_hub_id === $manifest->source_hub_id, 409);
                $parcel->current_hub_id = $destination->id;
                $parcel->save();
                $this->trackingService->updateStatus($parcel, 'received_at_hub', 'Received at Destination Hub',
                    $destination->name, 'Received on manifest '.$manifest->manifest_number, $userId);
                $manifest->shipments()->updateExistingPivot($parcel->id, ['status' => 'received']);
            }

            if ($manifest->status !== 'received' && ! $manifest->shipments()->withoutGlobalScope('workspace_access')->wherePivot('status', 'loaded')->exists()) {
                $manifest->update(['status' => 'received', 'received_at' => now()]);
            }

            return $manifest;
        }, 5);
    }
}
