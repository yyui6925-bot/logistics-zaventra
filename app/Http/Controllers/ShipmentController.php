<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Hub;
use App\Models\Invoice;
use App\Models\PostalCode;
use App\Models\Shipment;
use App\Services\CounterLedgerService;
use App\Services\CounterMoney;
use App\Services\RateCalculationService;
use App\Services\ShipmentBookingService;
use App\Services\ShipmentTrackingService;
use App\Services\ShippingLabelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShipmentController extends Controller
{
    public function __construct(
        protected ShipmentBookingService $bookingService,
        protected ShipmentTrackingService $trackingService,
        protected RateCalculationService $rateService,
        protected ShippingLabelService $labelService
    ) {}

    public function index(Request $request)
    {
        $companyId = auth()->user()->company_id;

        $query = Shipment::where('company_id', $companyId)
            ->with(['customer', 'branch', 'originHub', 'destinationHub']);

        if ($request->filled('search')) {
            $s = trim($request->search);
            $query->where(function ($q) use ($s) {
                $q->where('awb_number', 'like', "%{$s}%")
                    ->orWhere('reference_number', 'like', "%{$s}%")
                    ->orWhere('sender_name', 'like', "%{$s}%")
                    ->orWhere('receiver_name', 'like', "%{$s}%")
                    ->orWhere('receiver_phone', 'like', "%{$s}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_type')) {
            $query->where('payment_type', $request->payment_type);
        }

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        $shipments = $query->latest()->paginate(15)->withQueryString();
        $branches = Branch::where('company_id', $companyId)->get();

        return view('shipments.index', compact('shipments', 'branches'));
    }

    public function create()
    {
        $companyId = auth()->user()->company_id;

        $branches = Branch::where('company_id', $companyId)->get();
        $hubs = Hub::where('company_id', $companyId)->get();
        $customers = Customer::where('company_id', $companyId)->where('status', 'active')->get();
        $postalCodes = PostalCode::all();

        return view('shipments.create', compact('branches', 'hubs', 'customers', 'postalCodes'));
    }

    public function calculateRate(Request $request)
    {
        $companyId = auth()->user()->company_id;

        $validated = $request->validate([
            'origin_postal_code' => 'required',
            'destination_postal_code' => 'required',
            'chargeable_weight' => 'required|numeric|min:0.1',
            'service_type' => 'nullable|string',
            'payment_type' => 'nullable|string',
            'cod_amount' => 'nullable|numeric',
            'declared_value' => 'nullable|numeric',
            'customer_id' => 'nullable|exists:customers,id',
        ]);

        $customer = ! empty($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;

        $quote = $this->rateService->calculate(
            companyId: $companyId,
            originPin: $validated['origin_postal_code'],
            destinationPin: $validated['destination_postal_code'],
            chargeableWeight: (float) $validated['chargeable_weight'],
            serviceType: $validated['service_type'] ?? 'standard',
            paymentType: $validated['payment_type'] ?? 'prepaid',
            codAmount: (float) ($validated['cod_amount'] ?? 0),
            declaredValue: (float) ($validated['declared_value'] ?? 0),
            customer: $customer
        );

        return response()->json($quote);
    }

    public function store(Request $request)
    {
        $companyId = auth()->user()->company_id;

        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'booking_token' => 'required|uuid',
            'customer_id' => 'nullable|exists:customers,id',
            'reference_number' => 'nullable|string|max:100',
            'service_type' => 'required|in:standard,express,same_day,heavy',
            'payment_type' => 'required|in:prepaid,cod,to_pay,corporate_credit',
            'sender_name' => 'required|string|max:255',
            'sender_phone' => 'required|string|max:50',
            'sender_email' => 'nullable|email|max:255',
            'sender_address' => 'required|string',
            'sender_city' => 'required|string|max:100',
            'sender_state' => 'nullable|string|max:100',
            'sender_postal_code' => 'required|string|max:20',
            'receiver_name' => 'required|string|max:255',
            'receiver_phone' => 'required|string|max:50',
            'receiver_email' => 'nullable|email|max:255',
            'receiver_address' => 'required|string',
            'receiver_city' => 'required|string|max:100',
            'receiver_state' => 'nullable|string|max:100',
            'receiver_postal_code' => 'required|string|max:20',
            'content_description' => 'required|string|max:255',
            'declared_value' => 'nullable|numeric|min:0',
            'cod_amount' => 'nullable|numeric|min:0',
            'actual_weight' => 'required|numeric|min:0.05',
            'length' => 'nullable|numeric|min:1',
            'width' => 'nullable|numeric|min:1',
            'height' => 'nullable|numeric|min:1',
            'special_instructions' => 'nullable|string',
        ]);

        $validated['company_id'] = $companyId;
        $validated['booking_key'] = hash('sha256', 'web:'.auth()->id().':'.$validated['booking_token']);
        unset($validated['booking_token']);

        $shipment = $this->bookingService->book($validated, auth()->id());

        return redirect()->route('shipments.show', $shipment->id)
            ->with('success', "Shipment booked successfully! AWB: {$shipment->awb_number}");
    }

    public function show($id)
    {
        $companyId = auth()->user()->company_id;

        $shipment = Shipment::where('company_id', $companyId)
            ->with([
                'packages',
                'trackingEvents' => fn ($q) => $q->orderBy('id', 'desc'),
                'customer',
                'branch',
                'originHub',
                'destinationHub',
                'currentHub',
                'deliveryAgent',
                'pickupAgent',
                'deliveryProof',
                'deliveryAttempts',
                'codCollection',
            ])
            ->findOrFail($id);

        $labelData = $this->labelService->generateLabelData($shipment);
        $canCancel = $this->canCancel($shipment);

        return view('shipments.show', compact('shipment', 'labelData', 'canCancel'));
    }

    public function label($id)
    {
        $companyId = auth()->user()->company_id;
        $shipment = Shipment::where('company_id', $companyId)->with(['company', 'packages'])->findOrFail($id);

        $data = $this->labelService->generateLabelData($shipment);

        return view('labels.thermal', $data);
    }

    public function invoice($id)
    {
        $companyId = auth()->user()->company_id;
        $shipment = Shipment::where('company_id', $companyId)->with(['company', 'customer', 'packages'])->findOrFail($id);

        if ($shipment->currency) {
            $invoice = Invoice::where('company_id', $companyId)->where('counter_shipment_id', $shipment->id)->firstOrFail();

            return redirect()->route('pos.document', [$invoice->id, 'invoice']);
        }

        return view('shipments.invoice', compact('shipment'));
    }

    public function issueDeliveryCode(Request $request, int $id)
    {
        $actor = $request->user();
        [$shipment, $code] = DB::transaction(function () use ($actor, $id): array {
            $shipment = Shipment::where('company_id', $actor->company_id)->lockForUpdate()->findOrFail($id);
            abort_unless(in_array($shipment->status, ['booked', 'picked_up', 'received_at_hub', 'sorted', 'bagged', 'in_transit', 'out_for_delivery', 'failed_attempt'], true), 409);
            $code = (string) random_int(100000, 999999);
            $shipment->update(['secure_delivery_code' => $shipment->hashDeliveryCode($code), 'delivery_otp' => null]);
            DB::table('counter_audit_logs')->insert([
                'company_id' => $actor->company_id, 'employee_id' => $actor->id, 'event' => 'shipment.delivery_code_issued',
                'details' => json_encode(['shipment_id' => $shipment->id, 'branch_id' => $actor->branch_id], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return [$shipment, $code];
        }, 5);

        return response()->view('pos.delivery-code', compact('shipment', 'code'))->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function updateStatus(Request $request, $id)
    {
        $companyId = auth()->user()->company_id;
        $shipment = Shipment::where('company_id', $companyId)->findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:cancelled',
            'location' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        $result = DB::transaction(function () use ($shipment, $validated) {
            Company::lockForUpdate()->findOrFail($shipment->company_id);
            $shipment = Shipment::lockForUpdate()->findOrFail($shipment->id);
            if (! $this->canCancel($shipment)) {
                return back()->with('error', 'Only unpaid booked shipments can be cancelled. Use the scan, manifest, pickup, or delivery workflow for this shipment.');
            }
            $this->trackingService->updateStatus(
                shipment: $shipment,
                newStatus: 'cancelled',
                statusTitle: 'Cancelled',
                location: $validated['location'] ?? null,
                description: $validated['description'] ?? null,
                userId: auth()->id()
            );
            if ($shipment->currency) {
                $invoice = Invoice::where('company_id', $shipment->company_id)->where('counter_shipment_id', $shipment->id)->firstOrFail();
                $invoice->update(['payment_status' => 'void']);
                app(CounterLedgerService::class)->post($shipment->company_id, $invoice->branch_id, $invoice->currency, 'pos_void',
                    $invoice->id, CounterMoney::minor($invoice->total_amount), tax: CounterMoney::minor($invoice->tax_amount));
            }
        }, 5);

        return $result ?? back()->with('success', 'Shipment cancelled.');
    }

    private function canCancel(Shipment $shipment): bool
    {
        return $shipment->status === 'booked' && ! in_array($shipment->payment_status, ['paid', 'partial', 'collected'], true);
    }
}
