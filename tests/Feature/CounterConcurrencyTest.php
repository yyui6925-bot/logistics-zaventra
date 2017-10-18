<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use App\Services\CounterCheckoutService;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CounterConcurrencyTest extends TestCase
{
    private bool $isolatedSchemaUsed = false;

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedSchemaUsed) {
                $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_concurrent_mysql_checkouts_allocate_distinct_awbs_and_only_one_payment_per_token(): void
    {
        if (getenv('RUN_COUNTER_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Enable the opt-in concurrent checkout test on the isolated MySQL verification database.');
        }
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql' || $connection->getDatabaseName() !== 'zaventra_verify') {
            $this->fail('Concurrency testing requires the isolated zaventra_verify MySQL schema.');
        }

        $this->isolatedSchemaUsed = true;
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        config(['app.demo_password' => 'fictional-concurrency-password']);
        $this->seed(LocalDemoSeeder::class);
        $actor = User::where('email', 'north@zaventra.test')->firstOrFail();
        $data = [
            'branch_id' => $actor->branch_id, 'destination_branch_id' => Branch::where('code', 'SOUTH')->value('id'),
            'category' => 'document', 'service_code' => 'standard', 'actual_weight' => '1.00', 'documents_checked' => 1,
            'payment_method' => 'cash', 'content_description' => 'Fictional envelope',
            'sender_name' => 'Demo sender', 'sender_phone' => '5550101', 'sender_address' => '1 Sample Road',
            'sender_city' => 'Northport', 'sender_country' => hash('sha256', 'demo republic'),
            'receiver_name' => 'Demo receiver', 'receiver_phone' => '5550102', 'receiver_address' => '2 Sample Road',
            'receiver_city' => 'Southwick', 'receiver_country' => hash('sha256', 'sample islands'),
        ];
        $quote = app(CounterCheckoutService::class)->quote($actor, $actor->company, $data);
        $data += ['quote_token' => $quote['fingerprint'], 'amount_received' => $quote['total_freight']];
        $first = $data + ['checkout_token' => (string) Str::uuid()];
        $second = $data + ['checkout_token' => (string) Str::uuid()];

        $processes = [];
        foreach ([$first, $first, $second, $second] as $order) {
            $config = $connection->getConfig();
            $worker = new Process([PHP_BINARY, base_path('tests/Support/counter-checkout-worker.php')], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => $config['host'],
                'DB_PORT' => (string) $config['port'], 'DB_DATABASE' => $config['database'],
                'DB_USERNAME' => $config['username'], 'DB_PASSWORD' => $config['password'],
            ], json_encode([$actor->id, $order], JSON_THROW_ON_ERROR), 30);
            $worker->start();
            $processes[] = $worker;
        }
        try {
            foreach ($processes as $worker) {
                $this->assertSame(0, $worker->wait(), 'A checkout worker failed.');
            }
        } finally {
            foreach ($processes as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        }
        $ids = array_map(fn (Process $worker) => trim($worker->getOutput()), $processes);
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame($ids[2], $ids[3]);
        $this->assertNotSame($ids[0], $ids[2]);
        $this->assertSame(2, Invoice::count());
        $this->assertSame(2, Payment::count());
        $this->assertSame(2, Shipment::distinct()->count('awb_number'));
        $this->assertDatabaseCount('parcel_movements', 2);
        $this->assertDatabaseCount('journal_entries', 4);
    }
}
