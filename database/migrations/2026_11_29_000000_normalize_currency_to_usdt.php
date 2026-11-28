<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $conflict = DB::table('counter_closings')
                ->groupBy('company_id', 'branch_id', 'closing_date')
                ->havingRaw('COUNT(*) > 1')
                ->havingRaw("SUM(CASE WHEN currency <> 'USDT' THEN 1 ELSE 0 END) > 0")
                ->exists();
            if ($conflict) {
                throw new \RuntimeException('USDT normalization stopped: multiple cashier closings exist for the same branch and date. Resolve the duplicate closings before migrating.');
            }

            DB::table('companies')->update(['currency' => 'USDT', 'currency_symbol' => 'USDT']);
            DB::table('countries')->update(['currency' => 'USDT']);
            DB::table('shipments')->whereNotNull('currency')->update(['currency' => 'USDT']);
            DB::table('invoices')->where(fn ($query) => $query->whereNull('currency')->orWhere('currency', '<>', 'USDT'))->update(['currency' => 'USDT']);
            DB::table('courier_purchases')->where('currency', '<>', 'USDT')->update(['currency' => 'USDT']);
            DB::table('courier_purchase_payments')->where('currency', '<>', 'USDT')->update(['currency' => 'USDT']);
            DB::table('expenses')->whereNotNull('counter_currency')->update(['counter_currency' => 'USDT']);
            DB::table('counter_closings')->where('currency', '<>', 'USDT')->update(['currency' => 'USDT']);

            DB::table('companies')->whereNotNull('settings')->orderBy('id')->chunkById(200, function ($companies): void {
                foreach ($companies as $company) {
                    $settings = json_decode($company->settings, true);
                    if (! is_array($settings) || ! isset($settings['courier_pos']) || ! is_array($settings['courier_pos'])) {
                        continue;
                    }
                    $settings['courier_pos']['currency'] = 'USDT';
                    DB::table('companies')->where('id', $company->id)->update(['settings' => json_encode($settings, JSON_THROW_ON_ERROR)]);
                }
            });

            DB::table('invoices')->whereNotNull('counter_details')->orderBy('id')->chunkById(200, function ($invoices): void {
                foreach ($invoices as $invoice) {
                    $details = json_decode($invoice->counter_details, true);
                    if (! is_array($details) || ! array_key_exists('currency', $details) || $details['currency'] === 'USDT') {
                        continue;
                    }
                    $details['currency'] = 'USDT';
                    DB::table('invoices')->where('id', $invoice->id)->update(['counter_details' => json_encode($details, JSON_THROW_ON_ERROR)]);
                }
            });

            DB::table('ledger_accounts')->where('account_code', 'like', 'POS-%')->orderBy('id')->chunkById(200, function ($accounts): void {
                foreach ($accounts as $account) {
                    if (! preg_match('/\APOS-([^-]+)-(B\d+-.+)\z/', $account->account_code, $matches)) {
                        continue;
                    }
                    $code = 'POS-USDT-'.$matches[2];
                    if (DB::table('ledger_accounts')->where('company_id', $account->company_id)->where('account_code', $code)->where('id', '<>', $account->id)->exists()) {
                        throw new \RuntimeException('USDT normalization stopped: ledger account '.$code.' already exists for this company. Reconcile the duplicate counter accounts before migrating.');
                    }
                    DB::table('ledger_accounts')->where('id', $account->id)->update([
                        'account_code' => $code,
                        'account_name' => preg_replace('/\A[^ ]+ /', 'USDT ', $account->account_name),
                    ]);
                }
            });

            DB::table('journal_entries')->whereIn('reference_type', ['pos_invoice', 'pos_void', 'pos_payment', 'pos_purchase', 'pos_supplier_payment', 'pos_expense'])
                ->orderBy('id')->chunkById(200, function ($entries): void {
                    foreach ($entries as $entry) {
                        $space = strpos($entry->description, ' ');
                        if ($space !== false && strtoupper(substr($entry->description, 0, $space)) !== 'USDT') {
                            DB::table('journal_entries')->where('id', $entry->id)->update(['description' => 'USDT '.substr($entry->description, $space + 1)]);
                        }
                    }
                });
        });
    }

    public function down(): void
    {
        // Original per-record currencies cannot be reconstructed safely.
    }
};
