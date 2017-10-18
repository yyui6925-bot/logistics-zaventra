<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

class CounterLedgerService
{
    public function __construct(private AccountingService $ledger) {}

    public function ensureOpen(int $company, int $branch, string $currency): void
    {
        abort_if(DB::table('counter_closings')->where([
            'company_id' => $company, 'branch_id' => $branch, 'currency' => $currency, 'closing_date' => today()->toDateString(),
        ])->exists(), 409, 'This branch and currency have already been closed for today.');
    }

    public function post(int $company, int $branch, string $currency, string $event, int $reference, int $amount, bool $isCash = false, int $tax = 0): void
    {
        if ($amount === 0 || JournalEntry::where(['company_id' => $company, 'reference_type' => $event, 'reference_id' => $reference])->exists()) {
            return;
        }
        $tender = $isCash ? 'cash' : 'bank';
        $lines = match ($event) {
            'pos_invoice' => [['receivable', $amount], ['revenue', -($amount - $tax)], ['tax', -$tax]],
            'pos_void' => [['receivable', -$amount], ['revenue', $amount - $tax], ['tax', $tax]],
            'pos_payment' => [[$tender, $amount], ['receivable', -$amount]],
            'pos_purchase' => [['purchases', $amount], ['payable', -$amount]],
            'pos_supplier_payment' => [['payable', $amount], [$tender, -$amount]],
            'pos_expense' => [['expenses', $amount], [$tender, -$amount]],
        };
        $accounts = [
            'cash' => ['Counter cash', 'asset'], 'bank' => ['Counter electronic tenders', 'asset'],
            'receivable' => ['Counter receivables', 'asset'], 'payable' => ['Supplier payables', 'liability'],
            'revenue' => ['Courier freight and service income', 'revenue'], 'tax' => ['Counter tax collected', 'liability'],
            'purchases' => ['Courier purchases', 'expense'], 'expenses' => ['Counter operating expenses', 'expense'],
        ];
        $postings = [];
        foreach ($lines as [$code, $delta]) {
            if (! $delta) {
                continue;
            }
            [$name, $type] = $accounts[$code];
            $account = LedgerAccount::firstOrCreate(['company_id' => $company, 'account_code' => 'POS-'.$currency.'-B'.$branch.'-'.$code], [
                'counter_branch_id' => $branch, 'account_name' => $currency.' '.$name, 'account_type' => $type,
            ]);
            $postings[] = [
                'account_id' => $account->id,
                'debit' => CounterMoney::decimal(max(0, $delta)), 'credit' => CounterMoney::decimal(max(0, -$delta)),
            ];
        }
        $this->ledger->postJournalEntry($company, strtoupper($currency).' '.str_replace('_', ' ', $event), $postings, $event, $reference, $branch);
    }
}
