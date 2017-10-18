<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Hub;
use App\Models\Manifest;
use App\Models\ParcelMovement;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HubProcessingService;
use App\Services\ManifestService;
use App\Services\ShipmentTrackingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ParcelInventoryController extends Controller
{
    public function __construct(private HubProcessingService $hubs, private ManifestService $manifests, private ShipmentTrackingService $tracking) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate([
            'branch' => 'nullable|integer', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'q' => 'nullable|string|max:80', 'kind' => 'nullable|alpha_dash:ascii|max:40',
        ]);
        $from = Carbon::parse($data['from'] ?? today()->startOfMonth())->startOfDay();
        $to = Carbon::parse($data['to'] ?? today())->addDay()->startOfDay();
        abort_unless($from->lt($to), 422, 'Choose a valid reporting period.');
        $branches = $this->branches($actor)->get();
        $branchIds = $branches->pluck('id');
        if (isset($data['branch'])) {
            abort_unless($branchIds->contains((int) $data['branch']), 403);
            $branchIds = collect([(int) $data['branch']]);
        }
        $base = ParcelMovement::where('company_id', $actor->company_id)->whereIn('branch_id', $branchIds);
        $period = (clone $base)->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to);
        $opening = (int) (clone $base)->where('occurred_at', '<', $from)->sum('quantity_delta');
        $incoming = (int) (clone $period)->where('quantity_delta', '>', 0)->sum('quantity_delta');
        $outgoing = abs((int) (clone $period)->where('quantity_delta', '<', 0)->sum('quantity_delta'));
        $closing = $opening + $incoming - $outgoing;

        // The movement belongs to the branch even after the parcel moves to a different branch.
        $scopeShipment = fn ($shipment) => $shipment->withoutGlobalScope('workspace_access')->where('shipments.company_id', $actor->company_id);
        $history = (clone $period)->with(['shipment' => $scopeShipment, 'branch', 'employee']);
        if (! empty($data['q'])) {
            $history->whereHas('shipment', fn ($shipment) => $scopeShipment($shipment)->where('awb_number', 'like', '%'.$data['q'].'%'));
        }
        if (! empty($data['kind'])) {
            $history->where('kind', $data['kind']);
        }
        if ($request->boolean('csv')) {
            return response()->streamDownload(function () use ($history): void {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['AWB', 'Branch', 'Movement', 'Change in custody', 'Employee', 'Recorded at'], escape: '');
                foreach ($history->lazyById() as $movement) {
                    $cells = [$movement->shipment?->awb_number, $movement->branch?->name, $movement->kind, $movement->quantity_delta,
                        $movement->employee?->name, $movement->occurred_at->format('Y-m-d H:i:s')];
                    fputcsv($file, array_map(fn ($cell) => is_string($cell) && preg_match('/\A[\s]*[=+@-]/u', $cell) ? "'".$cell : $cell, $cells), escape: '');
                }
                fclose($file);
            }, 'parcel-movements.csv', ['Content-Type' => 'text/csv']);
        }

        $movements = $history->latest('id')->paginate(30)->withQueryString();
        $onHand = (clone $base)->selectRaw('shipment_id, branch_id, sum(quantity_delta) as held')
            ->groupBy('shipment_id', 'branch_id')->havingRaw('sum(quantity_delta) > 0')
            ->when(! empty($data['q']), fn ($query) => $query->whereHas('shipment', fn ($shipment) => $scopeShipment($shipment)->where('awb_number', 'like', '%'.$data['q'].'%')))
            ->with(['shipment' => $scopeShipment, 'branch'])->orderByDesc('shipment_id')->paginate(20, ['*'], 'stock')->withQueryString();
        $destinations = Branch::withoutGlobalScope('workspace_access')->where('company_id', $actor->company_id)
            ->where('status', 'active')->orderBy('name')->get();

        return view('pos.inventory', compact('branches', 'destinations', 'onHand', 'movements', 'opening', 'incoming', 'outgoing', 'closing', 'from', 'to'));
    }

    public function scan(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate([
            'branch_id' => 'required|integer', 'awb_number' => 'required|string|max:80',
            'action' => 'required|in:receive,dispatch', 'destination_branch_id' => 'nullable|required_if:action,dispatch|integer',
        ]);
        $branch = $this->branches($actor)->findOrFail($data['branch_id']);
        $result = DB::transaction(function () use ($actor, $branch, $data): string {
            Company::lockForUpdate()->findOrFail($actor->company_id);
            $shipment = Shipment::withoutGlobalScope('workspace_access')->where('company_id', $actor->company_id)
                ->where('awb_number', trim($data['awb_number']))->firstOrFail();

            if ($data['action'] === 'receive') {
                $manifest = Manifest::where('company_id', $actor->company_id)->whereIn('status', ['dispatched', 'received'])
                    ->whereHas('destinationHub', fn ($hub) => $hub->where('branch_id', $branch->id))
                    ->whereHas('shipments', fn ($items) => $items->withoutGlobalScope('workspace_access')->where('shipments.id', $shipment->id))
                    ->latest('id')->first();
                if ($manifest) {
                    $this->manifests->receiveOne($manifest, $shipment->id, $actor->id);
                } else {
                    abort_unless($shipment->branch_id === $branch->id || $shipment->currentHub?->branch_id === $branch->id, 404);
                    $hub = $shipment->currentHub ?? $this->hub($branch);
                    abort_unless($hub->branch_id === $branch->id, 404);
                    $this->hubs->inboundScan($hub, $shipment->awb_number, $actor->id);
                }

                return $shipment->awb_number.' received.';
            }

            $shipment = Shipment::withoutGlobalScope('workspace_access')->where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($shipment->id);
            abort_unless($shipment->currentHub?->branch_id === $branch->id, 404);
            $target = Branch::withoutGlobalScope('workspace_access')->where('company_id', $actor->company_id)->where('status', 'active')->findOrFail($data['destination_branch_id']);
            $destination = $this->hub($target);
            abort_if($target->id === $branch->id, 422, 'Choose a different destination branch.');
            if ($shipment->status === 'in_transit') {
                $same = Manifest::where('company_id', $actor->company_id)->where('status', 'dispatched')->where('source_hub_id', $shipment->current_hub_id)
                    ->where('destination_hub_id', $destination->id)->whereHas('shipments', fn ($items) => $items->where('shipments.id', $shipment->id))->exists();
                abort_unless($same, 409, 'This parcel is already in transit.');

                return $shipment->awb_number.' was already dispatched.';
            }
            $held = ParcelMovement::where('company_id', $actor->company_id)->where('branch_id', $branch->id)
                ->where('shipment_id', $shipment->id)->sum('quantity_delta');
            abort_unless($held > 0, 409, 'Receive this parcel into branch custody before dispatching.');
            $manifest = $this->manifests->createManifest($actor->company_id, $shipment->current_hub_id, $destination->id, shipmentIds: [$shipment->id]);
            $this->manifests->dispatch($manifest, $actor->id);

            return $shipment->awb_number.' dispatched on '.$manifest->manifest_number.'.';
        }, 5);

        return back()->with('success', $result);
    }

    public function exception(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate([
            'branch_id' => 'required|integer', 'awb_number' => 'required|string|max:80',
            'kind' => 'required|in:damaged,missing', 'notes' => 'required|string|min:5|max:250',
        ]);
        $branch = $this->branches($actor)->findOrFail($data['branch_id']);
        DB::transaction(function () use ($actor, $data, $branch): void {
            Company::lockForUpdate()->findOrFail($actor->company_id);
            $shipment = Shipment::where('company_id', $actor->company_id)->where('awb_number', $data['awb_number'])
                ->whereHas('currentHub', fn ($hub) => $hub->where('branch_id', $branch->id))->lockForUpdate()->firstOrFail();
            $held = ParcelMovement::where('company_id', $actor->company_id)->where('branch_id', $branch->id)
                ->where('shipment_id', $shipment->id)->sum('quantity_delta');
            abort_unless($held > 0 && $shipment->status !== $data['kind'], 409, 'This parcel is not eligible for the selected exception.');
            $this->tracking->updateStatus($shipment, $data['kind'], ucfirst($data['kind']), $branch->name, $data['notes'], $actor->id);
        }, 5);

        return back()->with('success', 'Parcel exception recorded.');
    }

    private function branches(User $actor): Builder
    {
        return Branch::where('company_id', $actor->company_id)->where('status', 'active')
            ->when(! $actor->isAdmin(), fn (Builder $query) => $query->whereKey($actor->branch_id))->orderBy('name');
    }

    private function hub(Branch $branch): Hub
    {
        return Hub::where('company_id', $branch->company_id)->where('branch_id', $branch->id)->where('status', 'active')->orderBy('id')->firstOrFail();
    }
}
