<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CodCollection;
use App\Models\CodSettlement;
use App\Models\Expense;
use App\Models\Hub;
use App\Models\HubScan;
use App\Models\Invoice;
use App\Models\Manifest;
use App\Models\PickupRequest;
use App\Models\Shipment;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();

        // 1. Delivery Agents go straight to their mobile app portal
        if ($user && $user->isDeliveryAgent()) {
            return redirect()->route('agent.portal');
        }

        // 2. Merchants & Retail Customers go straight to their client portal
        if ($user && $user->isCustomer()) {
            return redirect()->route('merchant.portal');
        }

        $companyId = $user->company_id;

        // Base query for shipments
        $shipmentsQuery = Shipment::where('company_id', $companyId);
        if ($request->filled('branch_id')) {
            $shipmentsQuery->where('branch_id', $request->branch_id);
        }

        // 3. Finance & Accounts Role Dashboard
        if ($user && $user->role === 'accountant') {
            $totalInvoiced = Invoice::where('company_id', $companyId)->whereNull('counter_shipment_id')->sum('total_amount');
            $paidInvoices = Invoice::where('company_id', $companyId)->whereNull('counter_shipment_id')->where('payment_status', 'paid')->sum('total_amount');
            $unpaidInvoices = Invoice::where('company_id', $companyId)->whereNull('counter_shipment_id')->where('payment_status', 'unpaid')->sum('total_amount');
            $totalExpenses = Expense::where('company_id', $companyId)->whereNull('counter_currency')->sum('amount');
            $totalCodCollected = CodCollection::where('company_id', $companyId)->sum('amount');
            $pendingCodDeposit = CodCollection::where('company_id', $companyId)->where('is_deposited_to_branch', false)->sum('amount');
            $pendingCodSettlements = CodSettlement::where('company_id', $companyId)->where('status', 'pending')->sum('net_payable');
            
            $recentInvoices = Invoice::where('company_id', $companyId)->with('customer')->latest()->take(6)->get();
            $recentExpenses = Expense::where('company_id', $companyId)->latest()->take(6)->get();

            return view('dashboard.finance', compact(
                'totalInvoiced',
                'paidInvoices',
                'unpaidInvoices',
                'totalExpenses',
                'totalCodCollected',
                'pendingCodDeposit',
                'pendingCodSettlements',
                'recentInvoices',
                'recentExpenses'
            ));
        }

        // 4. Operations & Hub Manager Dashboard
        if ($user && in_array($user->role, ['operations', 'hub_manager', 'branch_manager'])) {
            $pendingPickups = PickupRequest::where('company_id', $companyId)->where('status', 'pending')->count();
            $shipmentStats = (clone $shipmentsQuery)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('received_at_hub', 'sorted', 'bagged') THEN 1 ELSE 0 END), 0) as at_hub")
                ->selectRaw("COALESCE(SUM(CASE WHEN status = 'in_transit' THEN 1 ELSE 0 END), 0) as in_transit")
                ->selectRaw("COALESCE(SUM(CASE WHEN status = 'out_for_delivery' THEN 1 ELSE 0 END), 0) as out_for_delivery")
                ->selectRaw("COALESCE(SUM(CASE WHEN status = 'delivered' AND delivered_at >= ? AND delivered_at < ? THEN 1 ELSE 0 END), 0) as delivered_today", [today()->startOfDay(), today()->addDay()->startOfDay()])
                ->selectRaw("COALESCE(SUM(CASE WHEN status = 'failed_attempt' THEN 1 ELSE 0 END), 0) as failed_attempts")
                ->first();

            $atHubCount = (int) $shipmentStats->at_hub;
            $inTransitCount = (int) $shipmentStats->in_transit;
            $outForDeliveryCount = (int) $shipmentStats->out_for_delivery;
            $deliveredToday = (int) $shipmentStats->delivered_today;
            $failedAttempts = (int) $shipmentStats->failed_attempts;

            $activeManifests = Manifest::where('company_id', $companyId)->whereIn('status', ['draft', 'dispatched'])->with(['sourceHub', 'destinationHub'])->latest()->take(5)->get();
            $recentInboundScans = HubScan::with(['hub', 'shipment'])->latest()->take(6)->get();

            return view('dashboard.operations', compact(
                'pendingPickups',
                'atHubCount',
                'inTransitCount',
                'outForDeliveryCount',
                'deliveredToday',
                'failedAttempts',
                'activeManifests',
                'recentInboundScans'
            ));
        }

        // 5. System Administrator Master Dashboard (Default)
        $shipmentStats = (clone $shipmentsQuery)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'booked' THEN 1 ELSE 0 END), 0) as booked")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'picked_up' THEN 1 ELSE 0 END), 0) as picked_up")
            ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('in_transit', 'received_at_hub', 'sorted', 'bagged', 'dispatched') THEN 1 ELSE 0 END), 0) as in_transit")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'out_for_delivery' THEN 1 ELSE 0 END), 0) as out_for_delivery")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END), 0) as delivered")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'failed_attempt' THEN 1 ELSE 0 END), 0) as failed")
            ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('rto_initiated', 'rto_in_transit', 'rto_delivered') THEN 1 ELSE 0 END), 0) as rto")
            ->selectRaw("COALESCE(SUM(CASE WHEN currency IS NULL AND payment_status = 'paid' THEN total_freight ELSE 0 END), 0) as revenue")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'delivered' AND delivered_at IS NOT NULL AND estimated_delivery_at IS NOT NULL THEN 1 ELSE 0 END), 0) as measurable_deliveries")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'delivered' AND delivered_at IS NOT NULL AND estimated_delivery_at IS NOT NULL AND delivered_at <= estimated_delivery_at THEN 1 ELSE 0 END), 0) as on_time_deliveries")
            ->first();

        $totalShipments = (int) $shipmentStats->total;
        $bookedCount = (int) $shipmentStats->booked;
        $pickedUpCount = (int) $shipmentStats->picked_up;
        $inTransitCount = (int) $shipmentStats->in_transit;
        $outForDeliveryCount = (int) $shipmentStats->out_for_delivery;
        $deliveredCount = (int) $shipmentStats->delivered;
        $failedCount = (int) $shipmentStats->failed;
        $rtoCount = (int) $shipmentStats->rto;
        $totalRevenue = $shipmentStats->revenue;

        $codStats = CodCollection::where('company_id', $companyId)
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_deposited_to_branch = 0 THEN amount ELSE 0 END), 0) as pending')
            ->first();
        $totalCodCollected = $codStats->total;
        $pendingBranchDeposit = $codStats->pending;

        $measurableDeliveries = (int) $shipmentStats->measurable_deliveries;
        $deliverySuccessRate = $measurableDeliveries
            ? round((int) $shipmentStats->on_time_deliveries * 100 / $measurableDeliveries, 1)
            : null;

        $recentShipments = (clone $shipmentsQuery)->latest()->take(8)->get();

        $branches = Branch::where('company_id', $companyId)->get();
        $hubs = Hub::where('company_id', $companyId)->get();

        $statusDistribution = [
            'Booked' => $bookedCount,
            'Picked Up' => $pickedUpCount,
            'In Transit' => $inTransitCount,
            'Out for Delivery' => $outForDeliveryCount,
            'Delivered' => $deliveredCount,
            'Exceptions / RTO' => $failedCount + $rtoCount,
        ];

        return view('dashboard.index', compact(
            'totalShipments',
            'bookedCount',
            'pickedUpCount',
            'inTransitCount',
            'outForDeliveryCount',
            'deliveredCount',
            'failedCount',
            'rtoCount',
            'totalRevenue',
            'totalCodCollected',
            'pendingBranchDeposit',
            'deliverySuccessRate',
            'recentShipments',
            'branches',
            'hubs',
            'statusDistribution'
        ));
    }
}
