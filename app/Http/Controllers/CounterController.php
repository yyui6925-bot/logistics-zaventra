<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CounterCheckoutService;
use App\Services\ShippingLabelService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class CounterController extends Controller
{
    private const MONEY = ['required', 'numeric', 'min:0', 'max:99999999.99', 'regex:/\A\d+(\.\d{1,2})?\z/'];

    public function __construct(private CounterCheckoutService $counter, private ShippingLabelService $labels) {}

    public function create(Request $request)
    {
        $settings = CounterCheckoutService::configuration($request->user()->company);
        $origins = Branch::where('company_id', $request->user()->company_id)->where('status', 'active')->orderBy('name')->get();
        $destinations = Branch::withoutGlobalScope('workspace_access')->where('company_id', $request->user()->company_id)
            ->where('status', 'active')->whereIn('id', array_keys($settings['destinations'] ?? []))->orderBy('name')->get();

        $profile = $request->user()->company->settings['counter_profile'] ?? [];
        $logo = \App\Services\CounterBranding::logo($profile);

        return view('pos.checkout', compact('settings', 'origins', 'destinations', 'profile', 'logo'));
    }

    public function quote(Request $request)
    {
        return response()->json($this->counter->quote($request->user(), $request->user()->company, $request->validate($this->quoteRules())));
    }

    public function store(Request $request)
    {
        $rules = $this->quoteRules() + [
            'checkout_token' => 'required|uuid', 'quote_token' => 'required|string|size:64',
            'content_description' => 'required|string|max:255', 'documents_checked' => 'nullable|boolean',
            'amount_received' => self::MONEY, 'payment_method' => 'nullable|alpha_dash:ascii|max:32',
            'reference_no' => 'nullable|string|max:100',
        ];
        foreach (['sender', 'receiver'] as $side) {
            foreach (['name' => 120, 'phone' => 50, 'address' => 255, 'city' => 80, 'postal_code' => 20, 'country' => 64] as $field => $max) {
                $rules[$side.'_'.$field] = ($field === 'postal_code' ? 'nullable' : 'required').'|string|max:'.$max;
            }
            $rules[$side.'_state'] = 'nullable|string|max:80';
        }
        $sale = $this->counter->checkout($request->user(), $request->validate($rules));

        return redirect()->route('pos.show', $sale->id);
    }

    public function sales(Request $request)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100', 'branch' => 'nullable|integer',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:unpaid,partial,paid,void',
        ]);
        $query = $this->salesQuery($request->user())->with(['counterShipment', 'branch', 'employee', 'payments']);
        $search = $filters['q'] ?? null;
        if ($search) {
            $query->where(fn (Builder $q) => $q->where('invoice_number', 'like', '%'.$search.'%')
                ->orWhereHas('counterShipment', fn (Builder $s) => $s->where('awb_number', 'like', '%'.$search.'%')->orWhere('sender_name', 'like', '%'.$search.'%')));
        }
        foreach (['branch' => ['branch_id', '='], 'from' => ['invoice_date', '>='], 'to' => ['invoice_date', '<='], 'status' => ['payment_status', '=']] as $key => [$column, $operator]) {
            if (isset($filters[$key])) {
                $query->where($column, $operator, $filters[$key]);
            }
        }
        if ($request->boolean('csv')) {
            return response()->streamDownload(function () use ($query): void {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['AWB', 'Invoice', 'Customer', 'Branch', 'Employee', 'Currency', 'Shipping', 'Additional', 'Total', 'Received', 'Outstanding', 'Methods', 'Status', 'Date'], escape: '');
                foreach ($query->lazyById(200) as $sale) {
                    $row = [$sale->counterShipment?->awb_number, $sale->invoice_number, $sale->counterShipment?->sender_name,
                        $sale->branch?->name, $sale->employee?->name, config('app.currency'), $sale->counter_details['base_freight'],
                        $sale->counter_details['handling_fee'], $sale->total_amount, $sale->paid_amount, $sale->outstanding(),
                        $sale->payments->whereNull('reverses_id')->pluck('method_label')->unique()->implode(', '), $sale->payment_status, $sale->created_at->format('Y-m-d H:i:s')];
                    fputcsv($file, array_map(fn ($cell) => preg_match('/\A[\s]*[=+@-]/u', (string) $cell) ? "'".$cell : $cell, $row), escape: '');
                }
                fclose($file);
            }, 'counter-sales.csv', ['Content-Type' => 'text/csv']);
        }
        $sales = $query->latest('id')->paginate(25)->withQueryString();
        $branches = Branch::where('company_id', $request->user()->company_id)
            ->when(! $request->user()->isAdmin(), fn (Builder $q) => $q->whereKey($request->user()->branch_id))->orderBy('name')->get();

        return view('pos.sales', compact('sales', 'branches'));
    }

    public function show(Request $request, int $id)
    {
        $sale = $this->salesQuery($request->user())->with(['counterShipment', 'payments.employee', 'branch', 'employee'])->findOrFail($id);
        $methods = CounterCheckoutService::configuration($request->user()->company)['methods'] ?? [];

        return view('pos.sale', compact('sale', 'methods'));
    }

    public function document(Request $request, int $id, string $type)
    {
        abort_unless(in_array($type, ['invoice', 'receipt', 'waybill', 'label'], true), 404);
        $sale = $this->salesQuery($request->user())->with(['counterShipment', 'branch', 'employee', 'payments.employee'])->findOrFail($id);
        $shipment = $sale->counterShipment;
        abort_unless($shipment, 404);
        $pdf = $request->boolean('pdf');
        if ($type === 'label') {
            return $pdf ? $this->labels->generatePdf($shipment)->download($shipment->awb_number.'-label.pdf')
                : view('labels.thermal', $this->labels->generateLabelData($shipment));
        }
        abort_if($type === 'receipt' && $sale->payments->isEmpty(), 404);
        $thermal = $type === 'receipt' && $request->query('paper') !== 'a4';
        $profile = $sale->counter_details['branding'] ?? [];
        $logo = \App\Services\CounterBranding::logo($profile);
        $data = compact('sale', 'shipment', 'type', 'pdf', 'thermal', 'profile', 'logo');
        if (! $pdf) {
            return view('pos.document', $data);
        }

        $paper = $thermal ? [0, 0, 226.77, max(430, 290 + 50 * $sale->payments->count())] : 'a4';

        return Pdf::loadView('pos.document', $data)->setPaper($paper)->download($shipment->awb_number.'-'.$type.'.pdf');
    }

    public function payment(Request $request, int $id)
    {
        $sale = $this->salesQuery($request->user())->findOrFail($id);
        $validated = $request->validate([
            'payment_token' => 'required|uuid', 'amount_received' => self::MONEY,
            'payment_method' => 'required|alpha_dash:ascii|max:32', 'reference_no' => 'nullable|string|max:100',
        ]);
        $this->counter->recordPayment($request->user(), $sale, $validated);

        return back()->with('success', 'Payment recorded.');
    }

    public function reverse(Request $request, int $id, int $payment)
    {
        $sale = $this->salesQuery($request->user())->findOrFail($id);
        $data = $request->validate(['reason' => 'required|string|min:5|max:255']);
        $this->counter->reverse($request->user(), $sale, $payment, $data['reason']);

        return back()->with('success', 'Payment reversal recorded.');
    }

    private function salesQuery(User $actor): Builder
    {
        return Invoice::where('company_id', $actor->company_id)->whereNotNull('counter_shipment_id')
            ->when(! $actor->isAdmin(), fn (Builder $q) => $q->where('branch_id', '=', $actor->branch_id));
    }

    private function quoteRules(): array
    {
        return [
            'branch_id' => 'required|integer', 'destination_branch_id' => 'required|integer',
            'category' => 'required|alpha_dash:ascii|max:32', 'service_code' => 'required|alpha_dash:ascii|max:32',
            'actual_weight' => ['required', 'numeric', 'min:0.05', 'max:500', 'regex:/\A\d+(\.\d{1,2})?\z/'],
        ];
    }
}
