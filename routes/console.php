<?php

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Services\CounterLedgerService;
use App\Services\CounterMoney;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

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

Artisan::command('pos:check-deployment {instance}', function (): int {
    $instance = $this->argument('instance');
    $expected = match ($instance) {
        'production' => ['zaventra_pos', 'zv_prod_app', 'https://pos.zaventraholdings.com'],
        'staging' => ['zaventra_stage', 'zv_stage_app', 'https://localhost:8443'],
        default => null,
    };
    $mysql = config('database.connections.mysql');

    if (! $expected || ! app()->environment($instance) || config('app.debug') || filled(config('app.demo_password'))
        || config('app.url') !== $expected[2] || config('session.secure') !== true
        || config('session.http_only') !== true || config('session.domain') !== null || config('session.same_site') !== 'lax'
        || config('database.default') !== 'mysql' || $mysql['database'] !== $expected[0]
        || $mysql['username'] !== $expected[1] || $mysql['host'] !== '127.0.0.1'
        || $mysql['url'] || $mysql['unix_socket']) {
        $this->error('Check the instance environment, HTTPS cookies and dedicated loopback MySQL account.');

        return 1;
    }

    try {
        app('encrypter');
        $version = (string) DB::scalar('SELECT VERSION()');
        if (! str_starts_with($version, '8.4.') || str_contains($version, 'MariaDB')) {
            $this->error('The connected server is not MySQL 8.4.');

            return 1;
        }
        DB::table('migrations')->limit(1)->get();
    } catch (Throwable) {
        $this->error('Encryption or the migrated database is unavailable.');

        return 1;
    }

    $this->info('Deployment configuration, encryption and MySQL connection are ready.');

    return 0;
})->purpose('Validate private staging or production');

Artisan::command('pos:provision-admin {email} {--name=} {--currency=} {--country=}', function (): int {
    if ($this->call('pos:check-deployment', ['instance' => 'production']) !== 0
        || Company::withTrashed()->exists() || User::withTrashed()->exists()) {
        $this->error('Initial provisioning requires a checked and empty production database.');

        return 1;
    }
    $data = [
        'email' => strtolower($this->argument('email')), 'name' => $this->option('name'),
        'currency' => $this->option('currency'), 'country' => $this->option('country'),
    ];
    $validator = Validator::make($data, [
        'email' => 'required|email:rfc|max:255', 'name' => 'required|string|max:120',
        'currency' => ['required', 'regex:/\A[A-Z]{3}\z/'], 'country' => 'required|string|max:80',
    ]);
    if ($validator->fails()) {
        $this->error('Supply an approved administrator identity, currency code and country.');

        return 1;
    }

    $password = $this->secret('Administrator password (16–72 bytes)');
    $confirmation = $this->secret('Repeat administrator password');
    if (! is_string($password) || strlen($password) < 16 || strlen($password) > 72 || $password !== $confirmation) {
        $this->error('Password length or confirmation is invalid.');

        return 1;
    }

    DB::transaction(function () use ($data, $password): void {
        $company = Company::create([
            'code' => 'ZAVENTRA', 'name' => 'Zaventra Holdings', 'currency' => $data['currency'],
            'currency_symbol' => $data['currency'], 'country' => $data['country'], 'status' => 'active',
        ]);
        User::create([
            'company_id' => $company->id, 'email' => $data['email'], 'name' => $data['name'],
            'role' => 'admin', 'status' => 'active', 'password' => $password,
        ]);
    });

    $this->info('Initial administrator created. Configure approved counter rules before admitting staff.');

    return 0;
})->purpose('Create the first production administrator');

Artisan::command('pos:seed-staging', function (): int {
    if ($this->call('pos:check-deployment', ['instance' => 'staging']) !== 0 || Company::withTrashed()->exists()) {
        $this->error('Staging must pass its configuration checks and have an empty companies table.');

        return 1;
    }

    $password = $this->secret('Set the fictional staging password (16–72 bytes)');
    if (! is_string($password) || strlen($password) < 16 || strlen($password) > 72) {
        $this->error('Password length is invalid.');

        return 1;
    }

    config(['app.demo_password' => $password]);
    try {
        app(LocalDemoSeeder::class)->run();
    } finally {
        config(['app.demo_password' => null]);
    }
    $this->info('Fictional staging accounts created. Sign in as admin@zaventra.test over the SSH tunnel.');

    return 0;
})->purpose('Seed an empty private staging database with fictional data');
