<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\CodCollection;
use App\Models\CodSettlement;
use App\Models\Customer;
use App\Models\DeliveryRun;
use App\Models\Driver;
use App\Models\Expense;
use App\Models\Hub;
use App\Models\HubScan;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Manifest;
use App\Models\PickupRequest;
use App\Models\RateCard;
use App\Models\RtoRecord;
use App\Models\Shipment;
use App\Models\ShipmentBag;
use App\Models\User;
use App\Models\Vehicle;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user->status === 'active' && $user->company?->status === 'active', 403);
        $name = $request->route()->getName();
        $group = explode('.', $name)[0];
        $admin = $user->isAdmin();
        $operations = in_array($user->role, ['branch_manager', 'hub_manager', 'operations'], true);
        $finance = $user->role === 'accountant';
        $rider = $user->isDeliveryAgent();
        $merchant = $user->isCustomer();

        $allowed = match ($group) {
            'pos-settings' => $admin,
            'branch-staff' => $admin,
            'counter-reports' => $admin || $operations || $finance,
            'counter-finance' => $admin || $finance,
            'pos' => match ($name) {
                'pos.create', 'pos.quote', 'pos.store' => $admin || $operations,
                'pos.reverse', 'pos.purchase' => $admin || $finance,
                'pos.scan', 'pos.inventory' => $admin || $operations,
                'pos.exception' => $admin || in_array($user->role, ['branch_manager', 'hub_manager'], true),
                default => $admin || $operations || $finance,
            },
            'dashboard' => $admin || $operations || $finance || $rider || $merchant,
            'shipments' => $name === 'shipments.issue_code' ? ($admin || in_array($user->role, ['branch_manager', 'hub_manager'], true))
                : ($admin || $operations || ($merchant && $name !== 'shipments.update_status')
                || ($finance && in_array($name, ['shipments.index', 'shipments.show', 'shipments.invoice'], true))),
            'customers' => $admin || $operations || $finance,
            'pickups', 'hubs', 'manifests', 'rto' => $admin || $operations,
            'delivery' => str_starts_with($name, 'delivery.record_') ? $rider : ($admin || $operations),
            'agent' => $rider,
            'billing', 'cod' => $admin || $finance,
            'merchant' => $merchant,
            default => false,
        };
        abort_unless($allowed, 403);

        $branch = $operations || $rider ? $user->branch_id : null;
        if ($operations || $rider || ($finance && in_array($group, ['pos', 'counter-finance', 'counter-reports'], true))) {
            $branch ??= $user->branch_id;
            abort_unless($branch && Branch::where('company_id', $user->company_id)
                ->where('status', 'active')->whereKey($branch)->exists(), 403);
        }

        $customer = $merchant ? Customer::where('company_id', $user->company_id)
            ->where('user_id', $user->id)->where('status', 'active')->firstOrFail() : null;

        if ($customer) {
            $request->merge(['customer_id' => $customer->id]);
        }
        if ($operations && in_array($name, ['shipments.store', 'delivery.store', 'pickups.store'], true)) {
            abort_if($request->filled('branch_id') && (string) $request->input('branch_id') !== (string) $branch, 403);
            $request->merge(['branch_id' => $branch]);
        }

        $request->attributes->set('workspace_scope', [
            'company' => $user->company_id,
            'branch' => $operations ? $branch : null,
            'customer' => $customer?->id,
            'rider' => $rider ? $user->id : null,
            'financial_branch' => $finance ? $user->branch_id : null,
            'is_finance' => $finance,
        ]);
        $this->registerScopes();

        try {
            $this->authorizeReferences($request, $user, $branch);

            return $next($request);
        } finally {
            $request->attributes->remove('workspace_scope');
        }
    }

    private function registerScopes(): void
    {
        $models = [
            Branch::class, CodCollection::class, CodSettlement::class, Customer::class,
            DeliveryRun::class, Driver::class, Expense::class, Hub::class, HubScan::class,
            Invoice::class, JournalEntry::class, LedgerAccount::class, Manifest::class,
            PickupRequest::class, RateCard::class, RtoRecord::class, Shipment::class,
            ShipmentBag::class, Vehicle::class,
        ];

        foreach ($models as $model) {
            $model::addGlobalScope('workspace_access', static function (Builder $query) use ($model): void {
                $scope = request()->attributes->get('workspace_scope');
                if (! $scope) {
                    return;
                }

                $column = $query->qualifyColumn(...);
                if ($model === HubScan::class) {
                    $query->whereHas('hub', fn (Builder $hub) => $hub->when($scope['branch'], fn (Builder $local) => $local->where('branch_id', $scope['branch'])));
                    $query->whereHas('shipment');
                } else {
                    $query->where($column('company_id'), $scope['company']);
                }
                if ($scope['customer'] && in_array($model, [Shipment::class, CodSettlement::class, Customer::class], true)) {
                    $query->where($column($model === Customer::class ? 'id' : 'customer_id'), $scope['customer']);
                }
                if ($scope['rider'] && in_array($model, [Shipment::class, DeliveryRun::class], true)) {
                    $query->where($column('delivery_agent_id'), $scope['rider']);
                }

                if (in_array($model, [LedgerAccount::class, JournalEntry::class], true) && ($scope['is_finance'] || $scope['branch'])) {
                    $financialBranch = $scope['branch'] ?? $scope['financial_branch'];
                    $query->where(fn (Builder $entries) => $entries->whereNull($column('counter_branch_id'))
                        ->when($financialBranch, fn (Builder $local) => $local->orWhere($column('counter_branch_id'), $financialBranch)));
                }

                if ($model === Expense::class && $scope['is_finance']) {
                    $query->where(fn (Builder $expenses) => $expenses->whereNull($column('counter_currency'))
                        ->when($scope['financial_branch'], fn (Builder $local) => $local->orWhere($column('branch_id'), $scope['financial_branch'])));
                }

                if ($model === Invoice::class && ($scope['is_finance'] || $scope['branch'])) {
                    $financialBranch = $scope['branch'] ?? $scope['financial_branch'];
                    $query->where(fn (Builder $invoices) => $invoices->whereNull($column('counter_shipment_id'))
                        ->when($financialBranch, fn (Builder $local) => $local->orWhere($column('branch_id'), $financialBranch)));
                }

                $branch = $scope['branch'];
                if (! $branch) {
                    return;
                }

                match ($model) {
                    Branch::class => $query->whereKey($branch),
                    PickupRequest::class, DeliveryRun::class => $query->where($column('branch_id'), $branch),
                    Shipment::class => $query->where(fn (Builder $shipments) => $shipments
                        ->where($column('branch_id'), $branch)
                        ->orWhereHas('currentHub', fn (Builder $hub) => $hub->where('branch_id', $branch))),
                    ShipmentBag::class => $query->whereHas('originHub', fn (Builder $hub) => $hub->where('branch_id', $branch)),
                    Manifest::class => $query->where(fn (Builder $manifests) => $manifests
                        ->whereHas('sourceHub', fn (Builder $hub) => $hub->where('branch_id', $branch))
                        ->orWhereHas('destinationHub', fn (Builder $hub) => $hub->where('branch_id', $branch))),
                    RtoRecord::class => $query->whereHas('originalShipment'),
                    default => null,
                };
            });
        }
    }

    private function authorizeReferences(Request $request, User $user, ?int $branch): void
    {
        if ($request->isMethodSafe()) {
            return;
        }

        $references = [
            'branch_id' => Branch::class, 'customer_id' => Customer::class, 'rate_card_id' => RateCard::class,
            'hub_id' => Hub::class, 'source_hub_id' => Hub::class, 'origin_hub_id' => Hub::class,
            'destination_hub_id' => Hub::class, 'shipment_id' => Shipment::class, 'shipment_ids' => Shipment::class,
            'vehicle_id' => Vehicle::class, 'driver_id' => Driver::class,
        ];
        foreach ($references as $field => $model) {
            foreach ((array) $request->input($field) as $id) {
                abort_unless(is_scalar($id) && ctype_digit((string) $id), 422);
                $query = $model::query()->whereKey($id);
                if ($branch && in_array($field, ['hub_id', 'source_hub_id', 'origin_hub_id'], true)) {
                    $query->where('branch_id', $branch);
                }
                abort_unless($query->exists(), 403);
            }
        }

        foreach (['agent_id' => ['pickup_agent', 'delivery_agent', 'operations'], 'delivery_agent_id' => ['delivery_agent']] as $field => $roles) {
            if (! $request->filled($field)) {
                continue;
            }
            $id = $request->input($field);
            abort_unless(is_scalar($id) && ctype_digit((string) $id), 422);
            abort_unless(User::where('company_id', $user->company_id)->where('status', 'active')
                ->whereIn('role', $roles)->when($branch, fn (Builder $query) => $query->where('branch_id', $branch))
                ->whereKey($id)->exists(), 403);
        }
    }
}
