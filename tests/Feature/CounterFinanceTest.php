<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\User;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CounterFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_and_payment_post_once_and_close_locks_branch_tenders(): void
    {
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
        $finance = User::where('email', 'finance@zaventra.test')->firstOrFail();
        $north = User::where('email', 'north@zaventra.test')->firstOrFail();
        $south = User::where('email', 'south@zaventra.test')->firstOrFail();

        $this->actingAs($north)->get('/pos/finance')->assertForbidden();
        $this->actingAs($finance)->get('/pos/finance')->assertOk();
        $this->post('/pos/finance/suppliers', ['name'=>'Fictional Supplier', 'email'=>'supplier@example.test'])->assertRedirect();
        $purchase = ['supplier_id' => DB::table('courier_suppliers')->value('id'), 'branch_id' => $north->branch_id,
            'reference'=>'SUP-01', 'description'=>'Sample shipping supplies', 'quantity'=>3, 'unit_cost'=>'1.25', 'purchase_date'=>today()->toDateString()];
        $this->post('/pos/finance/purchases', array_replace($purchase, ['branch_id'=>$south->branch_id]))->assertForbidden();
        $this->post('/pos/finance/purchases', $purchase)->assertRedirect();
        $this->post('/pos/finance/purchases', $purchase)->assertRedirect();
        $this->post('/pos/finance/purchases', array_replace($purchase, ['quantity'=>4]))->assertConflict();
        $id = DB::table('courier_purchases')->value('id');
        $this->assertDatabaseHas('courier_purchases', ['total_amount'=>3.75, 'paid_amount'=>0]);

        $payment = ['amount'=>'1.50','method'=>'cash','token'=>(string) Str::uuid()];
        $this->post("/pos/finance/purchases/$id/payments", $payment)->assertRedirect();
        $this->post("/pos/finance/purchases/$id/payments", $payment)->assertRedirect();
        $this->postJson("/pos/finance/purchases/$id/payments", array_replace($payment,['token'=>(string) Str::uuid(),'amount'=>'2.26']))
            ->assertJsonValidationErrors('amount');
        $this->assertDatabaseCount('courier_purchase_payments', 1);
        $this->get("/pos/finance/purchases/$id")->assertOk()->assertSee('USDT 2.25');

        $expense = ['branch_id'=>$north->branch_id,'category'=>'Packaging','description'=>'Sample tape','amount'=>'0.20','method'=>'cash','token'=>(string) Str::uuid()];
        $this->post('/pos/finance/expenses',$expense)->assertRedirect();
        $this->post('/pos/finance/expenses',$expense)->assertRedirect();
        $this->assertDatabaseCount('expenses', 1);
        $this->assertSame(3, JournalEntry::count());
        $this->assertDatabaseHas('journal_entries', ['reference_type'=>'pos_supplier_payment','counter_branch_id'=>$north->branch_id]);

        $close = ['branch_id'=>$north->branch_id,'currency'=>'USDT','counted_cash'=>'8.30','opening_cash'=>'10.00','notes'=>'Fictional close'];
        $this->post('/pos/finance/closing', array_replace($close, ['currency'=>'PKR']))->assertSessionHasErrors('currency');
        $this->assertDatabaseCount('counter_closings', 0);
        $this->post('/pos/finance/closing',$close)->assertRedirect();
        $this->post('/pos/finance/closing',$close)->assertRedirect();
        $this->assertDatabaseHas('counter_closings',['expected_cash'=>8.30,'difference'=>0]);
        $this->assertDatabaseCount('counter_closings',1);
        $this->post('/pos/finance/expenses',array_replace($expense,['token'=>(string) Str::uuid()]))->assertConflict();
    }

    public function test_counter_finance_requires_existing_pos_configuration(): void
    {
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
        $finance = User::where('email', 'finance@zaventra.test')->firstOrFail();
        $settings = $finance->company->settings;
        unset($settings['courier_pos']);
        $finance->company->update(['settings' => $settings]);

        $this->actingAs($finance)->post('/pos/finance/expenses', [
            'branch_id' => $finance->branch_id, 'category' => 'Packaging', 'description' => 'Sample tape',
            'amount' => '0.20', 'method' => 'cash', 'token' => (string) Str::uuid(),
        ])->assertStatus(422);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_usdt_migration_stops_without_changes_when_cashier_closings_conflict(): void
    {
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
        $finance = User::where('email', 'finance@zaventra.test')->firstOrFail();
        $finance->company->update(['currency' => 'PKR']);
        foreach (['XTS', 'USDT'] as $currency) {
            DB::table('counter_closings')->insert([
                'company_id' => $finance->company_id, 'branch_id' => $finance->branch_id, 'employee_id' => $finance->id,
                'closing_date' => today()->toDateString(), 'currency' => $currency, 'opening_cash' => 0,
                'expected_cash' => 1, 'counted_cash' => 1, 'difference' => 0, 'tender_totals' => '{}', 'created_at' => now(),
            ]);
        }

        try {
            $migration = require database_path('migrations/2026_11_29_000000_normalize_currency_to_usdt.php');
            $migration->up();
            $this->fail('Conflicting cashier closings should stop normalization.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('multiple cashier closings', $exception->getMessage());
        }

        $this->assertSame('PKR', $finance->company->fresh()->currency);
        $this->assertSame(['USDT', 'XTS'], DB::table('counter_closings')->orderBy('currency')->pluck('currency')->all());
    }
}
