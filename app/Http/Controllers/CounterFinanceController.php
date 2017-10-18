<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use App\Services\CounterCheckoutService;
use App\Services\CounterLedgerService;
use App\Services\CounterMoney;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CounterFinanceController extends Controller
{
    private const MONEY = ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'regex:/\A\d+(\.\d{1,2})?\z/'];

    public function __construct(private CounterLedgerService $ledger) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $filters = $request->validate(['q' => 'nullable|string|max:80', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'branch' => 'nullable|integer']);
        $base = $this->scope($actor, 'courier_purchases');
        if (! empty($filters['branch'])) {
            $this->branch($actor, $filters['branch']);
            $base->where('branch_id', $filters['branch']);
        }
        if (! empty($filters['q'])) {
            $base->where(fn (Builder $query) => $query->where('reference', 'like', '%'.$filters['q'].'%')->orWhere('description', 'like', '%'.$filters['q'].'%'));
        }
        if (! empty($filters['from'])) {
            $base->where('purchase_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $base->where('purchase_date', '<=', $filters['to']);
        }
        $suppliers = DB::table('courier_suppliers')->where('company_id', $actor->company_id)->orderBy('name')->get();
        if ($request->boolean('csv')) {
            return response()->streamDownload(function () use ($base, $suppliers): void {
                $file = fopen('php://output', 'w');
                fputcsv($file, ['Reference','Supplier','Branch ID','Date','Description','Quantity','Unit cost','Currency','Total','Paid','Outstanding'], escape: '');
                foreach ($base->lazyById(200) as $row) {
                    $balance = CounterMoney::decimal(CounterMoney::minor((string) $row->total_amount) - CounterMoney::minor((string) $row->paid_amount));
                    $cells = [$row->reference, $suppliers->firstWhere('id', $row->supplier_id)?->name, $row->branch_id, $row->purchase_date, $row->description, $row->quantity, $row->unit_cost, $row->currency, $row->total_amount, $row->paid_amount, $balance];
                    fputcsv($file, array_map(fn ($cell) => preg_match('/\A[\s]*[=+@-]/u', (string) $cell) ? "'".$cell : $cell, $cells), escape: '');
                }
                fclose($file);
            }, 'courier-purchases.csv', ['Content-Type' => 'text/csv']);
        }
        $purchases = $base->latest('id')->paginate(20)->withQueryString();
        $branches = $this->branches($actor)->keyBy('id');
        $settings = CounterCheckoutService::configuration($actor->company);
        $closings = $this->scope($actor, 'counter_closings')->latest('id')->limit(12)->get();
        $expenses = $this->scope($actor, 'expenses')->whereNotNull('counter_currency')->latest('id')->limit(15)->get();

        return view('pos.finance', compact('purchases', 'suppliers', 'expenses', 'closings', 'branches', 'settings'));
    }

    public function supplier(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'nullable|email|max:120', 'phone' => 'nullable|string|max:50']);
        $actor = $request->user();
        DB::transaction(function () use ($actor, $data): void {
            Company::lockForUpdate()->findOrFail($actor->company_id);
            $query = DB::table('courier_suppliers')->where('company_id', $actor->company_id)->where('name', $data['name']);
            if ($query->exists()) {
                return;
            }
            DB::table('courier_suppliers')->insert([
                ...$data, 'company_id' => $actor->company_id, 'employee_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);

        return back()->with('success', 'Supplier available for purchasing.');
    }

    public function purchase(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer', 'supplier_id' => 'required|integer',
            'reference' => 'required|string|max:80', 'description' => 'required|string|max:255',
            'quantity' => 'required|integer|min:1|max:10000', 'unit_cost' => self::MONEY,
            'purchase_date' => 'required|date_format:Y-m-d|before_or_equal:today',
        ]);
        $actor = $request->user();
        $branch = $this->branch($actor, $data['branch_id']);
        $id = DB::transaction(function () use ($actor, $branch, $data): int {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            abort_unless(DB::table('courier_suppliers')->where('company_id', $company->id)->where('id', $data['supplier_id'])->exists(), 404);
            $reference = mb_strtoupper($data['reference']);
            $hash = $this->hash($data);
            $existing = DB::table('courier_purchases')->where([
                'company_id' => $company->id, 'supplier_id' => $data['supplier_id'], 'reference' => $reference,
            ])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This supplier document has already been entered.');

                return $existing->id;
            }
            $currency = $this->currency($company);
            $total = $data['quantity'] * CounterMoney::minor((string) $data['unit_cost']);
            abort_if($total > 9_999_999_999, 422, 'Purchase exceeds the supported amount.');
            $id = DB::table('courier_purchases')->insertGetId([
                ...$data, 'reference' => $reference, 'currency' => $currency, 'branch_id' => $branch->id,
                'company_id' => $company->id, 'employee_id' => $actor->id, 'request_hash' => $hash,
                'total_amount' => CounterMoney::decimal($total), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->ledger->post($company->id, $branch->id, $currency, 'pos_purchase', $id, $total);

            return $id;
        }, 5);

        return redirect()->route('counter-finance.purchase.show', $id);
    }

    public function showPurchase(Request $request, int $id)
    {
        $actor = $request->user();
        $purchase = $this->scope($actor, 'courier_purchases')->where('id', $id)->first();
        abort_unless($purchase, 404);
        $supplier = DB::table('courier_suppliers')->where('company_id', $actor->company_id)->where('id', $purchase->supplier_id)->first();
        $payments = $this->scope($actor, 'courier_purchase_payments')->where('purchase_id', $id)->orderBy('id')->get();
        $methods = CounterCheckoutService::configuration($actor->company)['methods'] ?? [];

        return view('pos.purchase', compact('purchase', 'supplier', 'payments', 'methods'));
    }

    public function paySupplier(Request $request, int $id)
    {
        $data = $request->validate($this->tenderRules());
        $actor = $request->user();
        DB::transaction(function () use ($actor, $data, $id): void {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $purchase = $this->scope($actor, 'courier_purchases')->where('id', $id)->lockForUpdate()->first();
            abort_unless($purchase, 404);
            $key = hash('sha256', 'supplier:'.$id.':'.$data['token']);
            $hash = $this->hash($data);
            $existing = DB::table('courier_purchase_payments')->where('payment_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409);

                return;
            }
            $amount = CounterMoney::minor((string) $data['amount']);
            $net = CounterMoney::minor((string) $purchase->paid_amount) + $amount;
            if ($net > CounterMoney::minor((string) $purchase->total_amount)) {
                throw ValidationException::withMessages(['amount' => 'Payment exceeds the supplier balance.']);
            }
            $method = $this->method($company, $data);
            $this->ledger->ensureOpen($company->id, $purchase->branch_id, $purchase->currency);
            $reference = $data['tender_ref'] ?? null;
            $refKey = $reference ? hash('sha256', $company->id.':'.$data['method'].':'.mb_strtoupper($reference)) : null;
            if ($refKey && DB::table('courier_purchase_payments')->where('reference_key', $refKey)->exists()) {
                throw ValidationException::withMessages(['tender_ref' => 'This supplier payment reference already exists.']);
            }
            $paymentId = DB::table('courier_purchase_payments')->insertGetId([
                'purchase_id' => $id, 'company_id' => $company->id, 'branch_id' => $purchase->branch_id,
                'employee_id' => $actor->id, 'amount' => CounterMoney::decimal($amount), 'method' => $data['method'],
                'method_label' => $method['label'], 'is_cash' => (bool) ($method['cash'] ?? ($data['method'] === 'cash')), 'reference' => $reference, 'reference_key' => $refKey,
                'payment_key' => $key, 'request_hash' => $hash, 'currency' => $purchase->currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('courier_purchases')->where('id', $id)->update(['paid_amount' => CounterMoney::decimal($net), 'updated_at' => now()]);
            $this->ledger->post($company->id, $purchase->branch_id, $purchase->currency, 'pos_supplier_payment', $paymentId, $amount, (bool) ($method['cash'] ?? ($data['method'] === 'cash')));
        }, 5);

        return back()->with('success', 'Supplier payment recorded.');
    }

    public function expense(Request $request)
    {
        $data = $request->validate($this->tenderRules() + [
            'branch_id' => 'required|integer', 'category' => 'required|string|max:80', 'description' => 'required|string|max:255',
        ]);
        $actor = $request->user();
        $branch = $this->branch($actor, $data['branch_id']);
        DB::transaction(function () use ($actor, $branch, $data): void {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $key = hash('sha256', 'expense:'.$actor->id.':'.$data['token']);
            $hash = $this->hash($data);
            $existing = Expense::where('company_id', $company->id)->where('counter_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->counter_request, $hash), 409);

                return;
            }
            $method = $this->method($company, $data);
            $currency = $this->currency($company);
            $this->ledger->ensureOpen($company->id, $branch->id, $currency);
            $amount = CounterMoney::minor((string) $data['amount']);
            $expense = Expense::create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'approved_by_id' => $actor->id,
                'category' => $data['category'], 'description' => $data['description'], 'amount' => CounterMoney::decimal($amount),
                'expense_date' => today(), 'counter_currency' => $currency, 'counter_method' => $data['method'],
                'counter_method_label' => $method['label'], 'counter_cash' => (bool) ($method['cash'] ?? ($data['method'] === 'cash')), 'counter_reference' => $data['tender_ref'] ?? null,
                'counter_key' => $key, 'counter_request' => $hash,
            ]);
            $this->ledger->post($company->id, $branch->id, $currency, 'pos_expense', $expense->id, $amount, (bool) ($method['cash'] ?? ($data['method'] === 'cash')));
        }, 5);

        return back()->with('success', 'Counter expense recorded.');
    }

    public function close(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer', 'currency' => 'required|regex:/\A[A-Z]{3}\z/',
            'opening_cash' => ['nullable','numeric','min:0','max:99999999.99','regex:/\A\d+(\.\d{1,2})?\z/'],
            'counted_cash' => ['required','numeric','min:0','max:99999999.99','regex:/\A\d+(\.\d{1,2})?\z/'],
            'notes' => 'nullable|string|max:255',
        ]);
        $actor = $request->user();
        $branch = $this->branch($actor, $data['branch_id']);
        DB::transaction(function () use ($data, $actor, $branch): void {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $identity = ['company_id' => $company->id, 'branch_id' => $branch->id, 'closing_date' => today()->toDateString(), 'currency' => $data['currency']];
            $existing = DB::table('counter_closings')->where($identity)->first();
            $cash = CounterMoney::minor((string) $data['counted_cash']);
            $opening = CounterMoney::minor((string) ($data['opening_cash'] ?? '0'));
            if ($existing) {
                abort_unless(CounterMoney::minor((string) $existing->counted_cash) === $cash && CounterMoney::minor((string) $existing->opening_cash) === $opening && $existing->notes === ($data['notes'] ?? null), 409);

                return;
            }

            $tenders = [];
            $income = DB::table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->where('payments.company_id', $company->id)->where('payments.branch_id', $branch->id)
                ->where('invoices.currency', $data['currency'])->whereDate('payments.created_at', today())->get(['payments.amount', 'payments.payment_method', 'payments.counter_cash as is_cash']);
            $out = DB::table('courier_purchase_payments')->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->where('currency', $data['currency'])->whereDate('created_at', today())->get(['amount', 'method', 'is_cash']);
            $expenses = DB::table('expenses')->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->where('counter_currency', $data['currency'])->whereDate('created_at', today())->get(['amount', 'counter_method as method', 'counter_cash as is_cash']);
            abort_unless($data['currency'] === $this->currency($company) || $income->isNotEmpty() || $out->isNotEmpty() || $expenses->isNotEmpty(), 422, 'Select the configured or a transacted currency.');
            $expected = $opening;
            foreach ($income as $payment) {
                $method = $payment->payment_method;
                $amount = CounterMoney::minor((string) $payment->amount);
                $tenders[$method] = ($tenders[$method] ?? 0) + $amount;
                $expected += $payment->is_cash ? $amount : 0;
            }
            foreach ($out->concat($expenses) as $payment) {
                $amount = CounterMoney::minor((string) $payment->amount);
                $tenders[$payment->method] = ($tenders[$payment->method] ?? 0) - $amount;
                $expected -= $payment->is_cash ? $amount : 0;
            }
            DB::table('counter_closings')->insert([
                ...$identity, 'employee_id' => $actor->id, 'opening_cash' => CounterMoney::decimal($opening), 'expected_cash' => CounterMoney::decimal($expected),
                'counted_cash' => CounterMoney::decimal($cash), 'difference' => CounterMoney::decimal($cash - $expected),
                'tender_totals' => json_encode(array_map(CounterMoney::decimal(...), $tenders), JSON_THROW_ON_ERROR),
                'notes' => $data['notes'] ?? null, 'created_at' => now(),
            ]);
        }, 5);

        return back()->with('success', 'Cashier closing recorded.');
    }

    private function branch(User $actor, int $id): Branch
    {
        abort_unless($actor->isAdmin() || $actor->branch_id === $id, 403);

        return Branch::where('company_id', $actor->company_id)->where('status', 'active')->findOrFail($id);
    }

    private function branches(User $actor)
    {
        return Branch::where('company_id', $actor->company_id)->where('status', 'active')
            ->when(! $actor->isAdmin(), fn ($query) => $query->whereKey($actor->branch_id))->orderBy('name')->get();
    }

    private function scope(User $actor, string $table): Builder
    {
        return DB::table($table)->where('company_id', $actor->company_id)
            ->when(! $actor->isAdmin(), fn ($query) => $query->where('branch_id', $actor->branch_id));
    }

    private function currency(Company $company): string
    {
        $currency = CounterCheckoutService::configuration($company)['currency'] ?? null;
        abort_unless($currency, 422, 'Configure a counter currency first.');

        return $currency;
    }

    private function method(Company $company, array $data): array
    {
        $method = CounterCheckoutService::configuration($company)['methods'][$data['method']] ?? null;
        if (! $method || ($method['reference'] && empty($data['tender_ref']))) {
            throw ValidationException::withMessages(['method' => 'Select an active payment method and provide any required reference.']);
        }

        return $method;
    }

    private function tenderRules(): array
    {
        return ['token' => 'required|uuid', 'amount' => self::MONEY, 'method' => 'required|alpha_dash:ascii|max:32', 'tender_ref' => 'nullable|string|max:100'];
    }

    private function hash(array $data): string
    {
        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
