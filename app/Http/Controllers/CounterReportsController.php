<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\CounterMoney;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class CounterReportsController extends Controller
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $finance = $actor->isAdmin() || $actor->role === 'accountant';
        $filter = $request->validate([
            'branch' => 'nullable|integer', 'period' => 'nullable|in:daily,monthly',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'q' => 'nullable|string|max:100',
        ]);
        $start = Carbon::parse($filter['from'] ?? (($filter['period'] ?? 'monthly') === 'daily' ? today() : today()->startOfMonth()))->startOfDay();
        $end = Carbon::parse($filter['to'] ?? today())->addDay()->startOfDay();
        abort_unless($start->lt($end) && $start->diffInDays($end) <= 366, 422, 'Choose a period of up to 366 days.');

        $branches = Branch::where('company_id', $actor->company_id)
            ->when(! $actor->isAdmin(), fn ($q) => $q->whereKey($actor->branch_id))->orderBy('name')->get();
        $ids = $branches->pluck('id');
        if (isset($filter['branch'])) {
            abort_unless($ids->contains((int) $filter['branch']), 403);
            $ids = collect([(int) $filter['branch']]);
        }
        $scopes = fn (string $table, string $branch = 'branch_id'): Builder => DB::table($table)->where($table.'.company_id', $actor->company_id)->whereIn($table.'.'.$branch, $ids);
        $inPeriod = fn (Builder $query, string $column): Builder => $query->where($column, '>=', $start)->where($column, '<', $end);
        $operations = [];
        foreach ($branches->whereIn('id', $ids) as $branch) {
            $operations[$branch->id] = ['branch' => $branch->name, 'booked' => 0, 'opening' => 0, 'received' => 0, 'released' => 0, 'closing' => 0, 'on_hand' => 0,
                'transfer_out' => 0, 'transfer_in' => 0, 'delivered' => 0, 'returned' => 0, 'exceptions' => 0];
        }
        $bookings = $inPeriod($scopes('shipments')->whereNull('deleted_at'), 'created_at');
        foreach ((clone $bookings)->selectRaw('branch_id, count(*) as parcel_count')->groupBy('branch_id')->get() as $row) {
            $operations[$row->branch_id]['booked'] = (int) $row->parcel_count;
        }

        $movements = $scopes('parcel_movements');
        foreach ((clone $movements)->selectRaw('branch_id, sum(quantity_delta) as quantity')->where('occurred_at', '<', $start)->groupBy('branch_id')->get() as $row) {
            $operations[$row->branch_id]['opening'] = (int) $row->quantity;
        }
        foreach ((clone $movements)->selectRaw('branch_id, sum(quantity_delta) as quantity')->groupBy('branch_id')->get() as $row) {
            $operations[$row->branch_id]['on_hand'] = (int) $row->quantity;
        }
        foreach ($inPeriod($movements, 'parcel_movements.occurred_at')->leftJoin('shipment_tracking_events as tracking', 'tracking.id', '=', 'parcel_movements.tracking_event_id')
            ->select(['parcel_movements.id', 'parcel_movements.branch_id', 'parcel_movements.kind', 'parcel_movements.quantity_delta', 'tracking.status_title'])
            ->lazyById(300, 'parcel_movements.id', 'id') as $movement) {
            $summary = &$operations[$movement->branch_id];
            $summary['received'] += max(0, $movement->quantity_delta);
            $summary['released'] += max(0, -$movement->quantity_delta);
            $summary['transfer_out'] += (int) ($movement->kind === 'in_transit');
            $summary['transfer_in'] += (int) ($movement->kind === 'received_at_hub' && $movement->status_title === 'Received at Destination Hub');
            $summary['delivered'] += (int) ($movement->kind === 'delivered');
            $summary['returned'] += (int) ($movement->kind === 'rto_delivered');
            $summary['exceptions'] += (int) in_array($movement->kind, ['damaged', 'missing'], true);
            unset($summary);
        }
        foreach ($operations as &$summary) {
            $summary['closing'] = $summary['opening'] + $summary['received'] - $summary['released'];
        }
        unset($summary);

        $financeRows = [];
        if ($finance) {
            $this->financial($financeRows, $scopes, $inPeriod, $start, $end);
        }
        if ($request->boolean('csv')) {
            return response()->streamDownload(function () use ($operations, $financeRows, $branches): void {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Branch', 'Booked', 'Opening', 'Received', 'Released', 'Closing', 'On hand', 'Transfers out', 'Transfers in', 'Delivered', 'Returned', 'Exceptions'], escape: '');
                foreach ($operations as $row) {
                    $row['branch'] = $this->safeCsv($row['branch']);
                    fputcsv($output, $row, escape: '');
                }
                if ($financeRows) {
                    fputcsv($output, [], escape: '');
                    fputcsv($output, ['Branch', 'Currency', 'Sales incl. tax', 'Net receipts', 'Supplier bills', 'Supplier payments', 'Paid expenses', 'Customer outstanding', 'Supplier outstanding', 'Operating P&L excl. tax'], escape: '');
                    foreach ($financeRows as $row) {
                        fputcsv($output, [$this->safeCsv($branches->find($row['branch'])?->name ?? ''), $row['currency'],
                            ...array_map(CounterMoney::decimal(...), array_values(array_diff_key($row, ['branch' => 1, 'currency' => 1])))], escape: '');
                    }
                }
                fclose($output);
            }, 'courier-report.csv', ['Content-Type' => 'text/csv']);
        }
        $shipments = $bookings->when(! empty($filter['q']), fn (Builder $query) => $query->where('awb_number', 'like', '%'.$filter['q'].'%'))
            ->select(['id', 'awb_number', 'branch_id', 'status', 'created_at'])->latest('id')->paginate(20)->withQueryString();

        return view('pos.reports', compact('branches', 'start', 'end', 'operations', 'financeRows', 'finance', 'shipments'));
    }

    private function financial(array &$rows, callable $scopes, callable $period, Carbon $start, Carbon $end): void
    {
        $add = static function (int $branch, string $currency, string $metric, int $value) use (&$rows): void {
            $currency = config('app.currency');
            $key = $branch.':'.$currency;
            $rows[$key] ??= ['branch'=>$branch, 'currency'=>$currency, 'sales'=>0, 'income'=>0, 'purchases'=>0, 'supplier_paid'=>0,
                'expenses'=>0, 'receivable'=>0, 'payable'=>0, 'profit'=>0];
            $rows[$key][$metric] += $value;
        };
        $minor = static fn ($value): int => CounterMoney::minor((string) $value);
        $invoices = $scopes('invoices')->whereNotNull('counter_shipment_id')->where('invoices.created_at', '<', $end)
            ->whereNotExists(fn ($voids) => $voids->selectRaw('1')->from('journal_entries')->whereColumn('journal_entries.company_id', 'invoices.company_id')
                ->where('reference_type', 'pos_void')->whereColumn('reference_id', 'invoices.id')->where('journal_entries.created_at', '<', $end));
        foreach ((clone $invoices)->select(['id', 'branch_id', 'currency', 'total_amount'])->lazyById(250) as $invoice) {
            $add($invoice->branch_id, $invoice->currency, 'receivable', $minor($invoice->total_amount));
        }
        foreach ($period(clone $invoices, 'invoices.created_at')->select(['id', 'branch_id', 'currency', 'total_amount'])->lazyById(250) as $invoice) {
            $add($invoice->branch_id, $invoice->currency, 'sales', $minor($invoice->total_amount));
        }
        $payments = $scopes('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')->whereNotNull('invoices.counter_shipment_id')
            ->where('payments.created_at', '<', $end)->select(['payments.id', 'payments.branch_id', 'payments.amount', 'invoices.currency']);
        foreach ((clone $payments)->lazyById(250, 'payments.id', 'id') as $payment) {
            $add($payment->branch_id, $payment->currency, 'receivable', -$minor($payment->amount));
        }
        foreach ($period($payments, 'payments.created_at')->lazyById(250, 'payments.id', 'id') as $payment) {
            $add($payment->branch_id, $payment->currency, 'income', $minor($payment->amount));
        }

        $purchases = $scopes('courier_purchases')->where('purchase_date', '<', $end->toDateString());
        foreach ((clone $purchases)->lazyById(250) as $purchase) {
            $add($purchase->branch_id, $purchase->currency, 'payable', $minor($purchase->total_amount));
        }
        foreach ($purchases->where('purchase_date', '>=', $start->toDateString())->lazyById(250) as $purchase) {
            $add($purchase->branch_id, $purchase->currency, 'purchases', $minor($purchase->total_amount));
        }
        $supplierPayments = $scopes('courier_purchase_payments')->where('created_at', '<', $end);
        foreach ((clone $supplierPayments)->lazyById(250) as $payment) {
            $add($payment->branch_id, $payment->currency, 'payable', -$minor($payment->amount));
        }
        foreach ($period($supplierPayments, 'created_at')->lazyById(250) as $payment) {
            $add($payment->branch_id, $payment->currency, 'supplier_paid', $minor($payment->amount));
        }
        foreach ($period($scopes('expenses')->whereNotNull('counter_currency'), 'created_at')->lazyById(250) as $expense) {
            $add($expense->branch_id, $expense->counter_currency, 'expenses', $minor($expense->amount));
        }
        $profit = $period($scopes('journal_entries', 'counter_branch_id'), 'journal_entries.created_at')
            ->join('journal_entry_lines', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_entry_lines.ledger_account_id')
            ->whereIn('ledger_accounts.account_type', ['revenue', 'expense'])->whereNotNull('ledger_accounts.counter_branch_id')
            ->select(['journal_entry_lines.id', 'journal_entries.counter_branch_id', 'ledger_accounts.account_code', 'journal_entry_lines.debit', 'journal_entry_lines.credit']);
        foreach ($profit->lazyById(250, 'journal_entry_lines.id', 'id') as $posting) {
            $currency = explode('-', $posting->account_code)[1];
            $add($posting->counter_branch_id, $currency, 'profit', $minor($posting->credit) - $minor($posting->debit));
        }
    }

    private function safeCsv(string $value): string
    {
        return preg_match('/\A[\s]*[=+@-]/u', $value) ? "'".$value : $value;
    }
}
