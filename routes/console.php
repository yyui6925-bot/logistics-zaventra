<?php

use App\Models\Company;
use App\Models\Invoice;
use App\Services\CounterLedgerService;
use App\Services\CounterMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pos:backfill-ledger', function (CounterLedgerService $ledger): void {
    Invoice::whereNotNull('counter_shipment_id')->orderBy('id')->chunkById(100, function ($invoices) use ($ledger): void {
        foreach ($invoices as $invoice) {
            DB::transaction(function () use ($invoice, $ledger): void {
                Company::lockForUpdate()->findOrFail($invoice->company_id);
                $invoice = Invoice::lockForUpdate()->findOrFail($invoice->id);
                $amount = CounterMoney::minor($invoice->total_amount);
                $tax = CounterMoney::minor($invoice->tax_amount);
                $ledger->post($invoice->company_id, $invoice->branch_id, $invoice->currency, 'pos_invoice', $invoice->id, $amount, tax: $tax);
                foreach ($invoice->payments()->get() as $payment) {
                    $ledger->post($invoice->company_id, $invoice->branch_id, $invoice->currency, 'pos_payment',
                        $payment->id, CounterMoney::minor($payment->amount), (bool) $payment->counter_cash);
                }
                if ($invoice->payment_status === 'void') {
                    $ledger->post($invoice->company_id, $invoice->branch_id, $invoice->currency, 'pos_void', $invoice->id, $amount, tax: $tax);
                }
            }, 5);
        }
    });
    $this->info('Existing counter entries reconciled with the journal.');
})->purpose('Post any older counter sales and payments missing from the ledger');
