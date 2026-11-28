<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Hub;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CounterCheckoutService
{
    public function __construct(
        private RateCalculationService $rates,
        private ShipmentBookingService $booking,
        private CounterLedgerService $ledger,
    ) {}

    public static function configuration(Company $company): array
    {
        $settings = $company->settings['courier_pos'] ?? [];
        $settings['currency'] = config('app.currency');

        return $settings;
    }

    public function quote(User $actor, Company $company, array $data): array
    {
        $settings = self::configuration($company);
        $service = $settings['services'][$data['service_code']] ?? null;
        $category = $settings['categories'][$data['category']] ?? null;
        $destination = $settings['destinations'][$data['destination_branch_id']] ?? null;
        if (! $service || ! $category || ! $destination) {
            throw ValidationException::withMessages(['service_code' => 'Select a configured service, category and destination.']);
        }

        $originBranch = $this->branch($actor, $data['branch_id']);
        $destinationBranch = $this->branch($actor, $data['destination_branch_id'], false);
        $originHub = $this->hub($originBranch);
        $destinationHub = $this->hub($destinationBranch);
        $route = $settings['routes'][$originBranch->id.'-'.$destinationBranch->id] ?? [];
        $quote = $this->rates->calculateCounter(
            $service, $destination, CounterMoney::minor((string) $data['actual_weight']),
            CounterMoney::minor((string) ($settings['origins'][$originBranch->id]['fee'] ?? '0')) +
            CounterMoney::minor((string) ($route['fee'] ?? '0')) + CounterMoney::minor((string) ($category['fee'] ?? '0'))
        );
        $quote += [
            'currency' => $settings['currency'],
            'service' => $service['label'],
            'category' => $category['label'],
            'origin_branch' => $originBranch->name,
            'destination_branch' => $destinationBranch->name,
            'origin_hub_id' => $originHub->id,
            'destination_hub_id' => $destinationHub->id,
            'eta_days' => (int) ($route['days'] ?? ($service['days'] + $destination['days'])),
            'documents' => array_values(array_unique(array_merge($category['documents'], $destination['documents'], $route['documents'] ?? []))),
            'method_rules' => $settings['methods'],
            'tax_percent' => $service['tax'],
        ];
        $quote['fingerprint'] = hash('sha256', json_encode([$quote, $data['service_code'], $data['category'], CounterMoney::minor((string) $data['actual_weight'])], JSON_THROW_ON_ERROR));

        return $quote;
    }

    public function checkout(User $actor, array $data): Invoice
    {
        return DB::transaction(function () use ($actor, $data): Invoice {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $this->branch($actor, $data['branch_id']);
            $key = hash('sha256', 'counter:'.$actor->id.':'.$data['checkout_token']);
            $requestHash = $this->fingerprint($data);
            $existing = Invoice::where('company_id', $company->id)->where('counter_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->counter_request, $requestHash), 409, 'This checkout has already been completed with different details.');

                return $existing;
            }

            $quote = $this->quote($actor, $company, $data);
            abort_unless(hash_equals($quote['fingerprint'], $data['quote_token']), 409, 'The quote changed. Review the new quote before completing checkout.');
            if ($quote['documents'] && empty($data['documents_checked'])) {
                throw ValidationException::withMessages(['documents_checked' => 'Confirm the document checklist before booking.']);
            }
            $countries = self::configuration($company)['countries'];
            if (! isset($countries[$data['sender_country']], $countries[$data['receiver_country']])) {
                throw ValidationException::withMessages(['sender_country' => 'Select configured sender and receiver countries.']);
            }

            $account = Customer::firstOrCreate(['company_id' => $company->id, 'account_number' => 'COUNTER-'.$company->id], [
                'name' => 'Counter customers', 'email' => 'counter@example.invalid', 'phone' => '-', 'customer_type' => 'retail',
            ]);

            $shipment = $this->booking->book([
                ...$data,
                'company_id' => $company->id,
                'customer_id' => $account->id,
                'booking_key' => $key,
                'service_type' => $data['service_code'],
                'payment_type' => 'prepaid',
                'sender_country' => $countries[$data['sender_country']],
                'receiver_country' => $countries[$data['receiver_country']],
                'sender_postal_code' => $data['sender_postal_code'] ?? '',
                'receiver_postal_code' => $data['receiver_postal_code'] ?? '',
                'origin_hub_id' => $quote['origin_hub_id'],
                'destination_hub_id' => $quote['destination_hub_id'],
                'length' => 0, 'width' => 0, 'height' => 0,
            ], $actor->id, $quote);
            $invoice = Invoice::create([
                'company_id' => $company->id, 'branch_id' => $data['branch_id'], 'employee_id' => $actor->id,
                'customer_id' => $account->id, 'counter_shipment_id' => $shipment->id,
                'invoice_number' => 'POS-'.$shipment->awb_number,
                'invoice_date' => today(), 'due_date' => today(),
                'counter_key' => $key, 'counter_request' => $requestHash,
                'subtotal' => $quote['subtotal'], 'tax_amount' => $quote['gst_tax'],
                'total_amount' => $quote['total_freight'], 'paid_amount' => '0.00', 'payment_status' => 'unpaid',
                'currency' => $quote['currency'], 'counter_details' => [...$quote, 'branding' => $company->settings['counter_profile'] ?? []],
            ]);
            $invoice->items()->create([
                'shipment_id' => $shipment->id, 'description' => $quote['service'].' / '.$quote['category'],
                'quantity' => 1, 'unit_price' => $quote['subtotal'], 'tax_amount' => $quote['gst_tax'],
                'total_amount' => $quote['total_freight'], 'tax_percent' => $quote['tax_percent'],
            ]);
            $this->ledger->post($company->id, $invoice->branch_id, $invoice->currency, 'pos_invoice', $invoice->id,
                CounterMoney::minor($invoice->total_amount), tax: CounterMoney::minor($invoice->tax_amount));
            if (CounterMoney::minor((string) $data['amount_received']) > 0) {
                $this->capture($actor, $invoice, $data + ['payment_token' => $data['checkout_token']], $quote['method_rules']);
            }

            return $invoice;
        }, 5);
    }

    public function recordPayment(User $actor, Invoice $invoice, array $data): void
    {
        DB::transaction(function () use ($actor, $invoice, $data): void {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
            $this->capture($actor, $invoice, $data, self::configuration($company)['methods'] ?? []);
        }, 5);
    }

    public function reverse(User $actor, Invoice $invoice, int $paymentId, string $reason): void
    {
        DB::transaction(function () use ($actor, $invoice, $paymentId, $reason): void {
            Company::lockForUpdate()->findOrFail($actor->company_id);
            $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
            $payment = $invoice->payments()->where('company_id', $actor->company_id)->whereNull('reverses_id')->findOrFail($paymentId);
            $existing = $invoice->payments()->where('reverses_id', $payment->id)->first();
            if ($existing) {
                abort_unless($existing->notes === $reason, 409, 'This payment already has a reversal.');

                return;
            }
            $this->ledger->ensureOpen($invoice->company_id, $invoice->branch_id, $invoice->currency);
            $reversal = $invoice->payments()->create([
                'company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id, 'branch_id' => $invoice->branch_id,
                'employee_id' => $actor->id, 'reverses_id' => $payment->id, 'payment_number' => 'REV-'.$payment->id,
                'amount' => CounterMoney::decimal(-CounterMoney::minor($payment->amount)),
                'payment_method' => $payment->payment_method, 'method_label' => $payment->method_label,
                'payment_date' => today(), 'notes' => $reason, 'counter_cash' => $payment->counter_cash,
            ]);
            $this->ledger->post($invoice->company_id, $invoice->branch_id, $invoice->currency, 'pos_payment', $reversal->id, CounterMoney::minor($reversal->amount), (bool) $reversal->counter_cash);
            $this->syncBalance($invoice);
        }, 5);
    }

    private function capture(User $actor, Invoice $invoice, array $data, array $methods): void
    {
        $number = 'PAY-'.hash('sha256', $invoice->id.':'.$data['payment_token']);
        $requestHash = $this->fingerprint(array_intersect_key($data, array_flip(['amount_received', 'payment_method', 'reference_no'])));
        $existing = $invoice->payments()->where('payment_number', $number)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->counter_request, $requestHash), 409, 'This payment request has already been used.');

            return;
        }

        $method = $data['payment_method'] ?? '';
        $reference = $data['reference_no'] ?? null;
        $amount = CounterMoney::minor((string) $data['amount_received']);
        $balance = CounterMoney::minor($invoice->total_amount) - CounterMoney::minor($invoice->paid_amount);
        if (! isset($methods[$method]) || ($methods[$method]['reference'] && ! $reference)) {
            throw ValidationException::withMessages(['payment_method' => 'Select an active payment method and provide its required reference.']);
        }
        if ($amount <= 0 || $amount > $balance || $invoice->counterShipment->status === 'cancelled') {
            throw ValidationException::withMessages(['amount_received' => 'Enter a positive amount within the open balance of an active booking.']);
        }
        $referenceKey = $reference ? hash('sha256', $invoice->company_id.':'.$method.':'.mb_strtoupper($reference)) : null;
        if ($referenceKey && Payment::where('counter_reference', $referenceKey)->exists()) {
            throw ValidationException::withMessages(['reference_no' => 'This transaction reference is already recorded.']);
        }

        $this->ledger->ensureOpen($invoice->company_id, $invoice->branch_id, $invoice->currency);
        $isCash = (bool) ($methods[$method]['cash'] ?? ($method === 'cash'));
        $payment = $invoice->payments()->create([
            'company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id, 'branch_id' => $invoice->branch_id,
            'employee_id' => $actor->id, 'payment_number' => $number, 'counter_reference' => $referenceKey,
            'counter_request' => $requestHash, 'amount' => CounterMoney::decimal($amount),
            'payment_method' => $method, 'method_label' => $methods[$method]['label'],
            'reference_no' => $reference, 'payment_date' => today(), 'counter_cash' => $isCash,
        ]);
        $this->ledger->post($invoice->company_id, $invoice->branch_id, $invoice->currency, 'pos_payment', $payment->id, $amount, $isCash);
        $this->syncBalance($invoice);
    }

    private function syncBalance(Invoice $invoice): void
    {
        $net = $invoice->payments()->pluck('amount')->sum(fn ($amount): int => CounterMoney::minor((string) $amount));
        $total = CounterMoney::minor($invoice->total_amount);
        $status = $net === $total ? 'paid' : ($net > 0 ? 'partial' : 'unpaid');
        $invoice->update(['paid_amount' => CounterMoney::decimal($net), 'payment_status' => $status]);
        $invoice->counterShipment()->update(['payment_status' => $status === 'unpaid' ? 'pending' : $status]);
    }

    private function branch(User $actor, int $branchId, bool $origin = true): Branch
    {
        abort_if($origin && ! $actor->isAdmin() && (int) $actor->branch_id !== $branchId, 403);

        return Branch::withoutGlobalScope('workspace_access')->where('company_id', $actor->company_id)
            ->where('status', 'active')->findOrFail($branchId);
    }

    private function hub(Branch $branch): Hub
    {
        $hub = Hub::where('company_id', $branch->company_id)->where('branch_id', $branch->id)->where('status', 'active')->orderBy('id')->first();
        if (! $hub) {
            throw ValidationException::withMessages(['destination_branch_id' => 'Both branches need an active hub for parcel custody.']);
        }

        return $hub;
    }

    private function fingerprint(array $data): string
    {
        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
