<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CounterCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
    }

    public function test_counter_checkout_creates_consistent_shipment_invoice_and_payment(): void
    {
        $north = $this->user('north');
        $this->actingAs($north)->get('/pos')->assertOk()->assertSee('Courier POS');
        $data = $this->order();
        $this->post('/pos', $data)->assertRedirect();
        $invoice = Invoice::firstOrFail();
        $shipment = Shipment::firstOrFail();
        $payment = Payment::firstOrFail();

        $this->assertEquals($shipment->id, $invoice->counter_shipment_id);
        $this->assertSame('USDT', $shipment->currency);
        $this->assertSame('USDT', $invoice->currency);
        $this->assertSame('USDT', $invoice->counter_details['currency']);
        $this->assertSame('29.00', $invoice->total_amount);
        $this->assertSame('29.00', $shipment->total_freight);
        $this->assertSame('12.30', $invoice->paid_amount);
        $this->assertSame('16.70', $invoice->outstanding());
        $this->assertSame('12.30', $payment->amount);
        $this->assertSame('partial', $shipment->payment_status);
        $this->assertSame('Sample Islands', $shipment->receiver_country);
        $this->assertEquals($north->id, $payment->employee_id);
        $this->assertEquals($shipment->origin_hub_id, $shipment->current_hub_id);
        $this->assertEquals($this->user('south')->branch_id, $shipment->destinationHub->branch_id);
        $this->assertSame(3, $invoice->counter_details['eta_days']);
        $this->assertSame('0.00', $shipment->volumetric_weight);
        $this->assertDatabaseHas('parcel_movements', ['shipment_id' => $shipment->id, 'branch_id' => $north->branch_id, 'employee_id' => $north->id, 'kind' => 'counter_intake', 'quantity_delta' => 1]);

        $this->post('/pos', $data)->assertRedirect(route('pos.show', $invoice->id));
        $this->post('/pos', array_replace($data, ['amount_received' => '12.40']))->assertConflict();
        $this->assertDatabaseCount('shipments', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->get('/pos/sales?q='.$shipment->awb_number.'&status=partial')->assertOk()->assertSee('Fictional Sender');
        $this->get('/pos/sales?q='.$shipment->awb_number.'&csv=1')->assertOk()->assertDownload('counter-sales.csv');
        $this->get('/shipments/'.$shipment->id)->assertOk();
        $this->get('/track/'.$shipment->awb_number)->assertOk()->assertDontSee('Fictional Sender')->assertDontSee('Fictional Receiver');
        $this->get(route('pos.show', $invoice))->assertOk()->assertSee('USDT 16.70');
        foreach (['invoice', 'receipt', 'waybill', 'label'] as $type) {
            $this->get(route('pos.document', [$invoice->id, $type]))->assertOk()->assertSee($shipment->awb_number);
            $this->get(route('pos.document', [$invoice->id, $type, 'pdf' => 1]))
                ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload($shipment->awb_number.'-'.$type.'.pdf');
        }
    }

    public function test_payments_are_repeatable_and_reversals_append_an_audit_record(): void
    {
        $this->actingAs($this->user('north'))->post('/pos', $this->order())->assertRedirect();
        $invoice = Invoice::firstOrFail();
        $url = route('pos.payment', $invoice);
        $payment = ['payment_token' => (string) Str::uuid(), 'amount_received' => '16.70', 'payment_method' => 'cash'];
        $this->post($url, $payment)->assertRedirect();
        $this->post($url, $payment)->assertRedirect();
        $this->assertSame('paid', $invoice->fresh()->payment_status);
        $this->assertSame('paid', $invoice->counterShipment->fresh()->payment_status);
        $latest = Payment::latest('id')->firstOrFail();
        $reverse = route('pos.reverse', [$invoice->id, $latest->id]);
        $this->post($reverse, ['reason' => 'Card was returned'])->assertForbidden();

        $finance = $this->user('finance');
        $this->actingAs($finance)->post($reverse, ['reason' => 'Cash returned'])->assertRedirect();
        $this->post($reverse, ['reason' => 'Cash returned'])->assertRedirect();
        $this->post($reverse, ['reason' => 'Different reason'])->assertConflict();
        $this->assertDatabaseCount('payments', 3);
        $reversal = Payment::where('reverses_id', $latest->id)->firstOrFail();
        $this->assertEquals($finance->id, $reversal->employee_id);
        $this->assertSame('-16.70', $reversal->amount);
        $this->assertSame('partial', $invoice->fresh()->payment_status);
        $this->assertSame('16.70', $invoice->fresh()->outstanding());
    }

    public function test_invalid_or_duplicate_payments_leave_no_unpaid_orphaned_booking(): void
    {
        $this->actingAs($this->user('north'));
        $data = $this->order();
        $this->postJson('/pos', array_replace($data, ['actual_weight' => '0.01']))->assertUnprocessable();
        $this->postJson('/pos', array_replace($data, ['documents_checked' => 0]))->assertJsonValidationErrors('documents_checked');
        $this->postJson('/pos', array_replace($data, ['amount_received' => '29.01']))->assertJsonValidationErrors('amount_received');
        $this->postJson('/pos', array_replace($data, ['reference_no' => null]))->assertJsonValidationErrors('payment_method');
        $this->assertDatabaseCount('shipments', 0);
        $this->assertDatabaseCount('invoices', 0);
        $this->post('/pos', $data)->assertRedirect();
        $this->postJson('/pos', array_replace($data, ['checkout_token' => (string) Str::uuid(), 'reference_no' => 'fixture-ref']))
            ->assertJsonValidationErrors('reference_no');
        $this->assertDatabaseCount('shipments', 1);
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_a_payment_write_failure_rolls_back_every_checkout_record(): void
    {
        $this->actingAs($this->user('north'));
        $data = $this->order();
        Payment::creating(fn () => throw new \RuntimeException('Simulated write failure'));
        $this->postJson('/pos', $data)->assertServerError();
        foreach (['shipments', 'shipment_packages', 'invoices', 'invoice_items', 'payments'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_counter_records_respect_branch_role_and_company_boundaries(): void
    {
        $this->get('/pos')->assertRedirect('/login');
        $this->actingAs($this->user('north'));
        $data = $this->order();
        $this->get('/pos/settings')->assertForbidden();
        $this->postJson('/pos/quote', array_replace($data, ['branch_id' => $this->user('south')->branch_id]))->assertForbidden();
        $this->post('/pos', $data)->assertRedirect();
        $sale = Invoice::firstOrFail();
        $this->actingAs($this->user('south'))->get(route('pos.show', $sale))->assertNotFound();
        $this->get(route('pos.document', [$sale->id, 'invoice']))->assertNotFound();
        $this->get('/pos/sales')->assertOk()->assertDontSee('Fictional Sender');
        $this->actingAs($this->user('rider'))->get('/pos')->assertForbidden();
        $other = Company::create(['name' => 'Separate operator', 'code' => 'OTHER']);
        $actor = User::factory()->create(['company_id' => $other->id, 'role' => 'admin', 'status' => 'active']);
        $this->actingAs($actor)->get(route('pos.show', $sale))->assertNotFound();
    }

    public function test_admin_can_update_settings_and_old_quote_cannot_change_the_invoice(): void
    {
        $this->actingAs($this->user('north'));
        $data = $this->order();
        $admin = $this->user('admin');
        $settings = $admin->company->settings['courier_pos'];
        $form = $settings;
        $form['countries'] = array_values($settings['countries']);
        foreach (['destinations', 'categories'] as $section) {
            $form[$section] = array_map(function ($entry) {
                $entry['documents'] = implode("\n", $entry['documents']);

                return $entry;
            }, array_values($settings[$section]));
        }
        $form['services']['standard']['base'] = '19.40';
        $form['currency'] = 'PKR';
        $this->actingAs($admin)->get('/pos/settings')->assertOk();
        $this->post('/pos/settings', $form)->assertSessionHasErrors('currency');
        $form['currency'] = 'USDT';
        $this->post('/pos/settings', $form)->assertRedirect();
        $this->assertDatabaseHas('counter_audit_logs', ['employee_id' => $admin->id, 'event' => 'settings.updated']);
        $this->actingAs($this->user('north'))->postJson('/pos', $data)->assertConflict();
        $this->assertDatabaseCount('invoices', 0);
        $fresh = $this->postJson('/pos/quote', $data)->assertOk()->assertJsonPath('total_freight', '33.40');
        $this->post('/pos', array_replace($data, ['quote_token' => $fresh->json('fingerprint')]))->assertRedirect();
        $this->assertSame('33.40', Invoice::firstOrFail()->total_amount);
    }

    public function test_period_reports_reconcile_branch_stock_and_money_from_recorded_rows(): void
    {
        $north = $this->user('north');
        $this->actingAs($north);
        $order = $this->order();
        unset($order['receiver_postal_code']);
        $this->post('/pos', $order)->assertRedirect();

        $this->get('/pos/reports?period=daily')->assertOk()->assertViewHas('operations', fn ($rows) => $rows[$north->branch_id]['booked'] === 1
            && $rows[$north->branch_id]['received'] === 1 && $rows[$north->branch_id]['closing'] === 1)->assertDontSee('Operating P&amp;L', false);
        $this->get('/pos/reports?branch='.$this->user('south')->branch_id)->assertForbidden();
        $this->actingAs($this->user('finance'))->get('/pos/reports?period=monthly')->assertOk()
            ->assertViewHas('financeRows', fn ($rows) => $rows[$north->branch_id.':USDT']['receivable'] === 1670
                && $rows[$north->branch_id.':USDT']['income'] === 1230 && $rows[$north->branch_id.':USDT']['profit'] === 2900);
        $this->get('/pos/reports?csv=1')->assertOk()->assertDownload('courier-report.csv');
    }

    public function test_only_admin_changes_the_print_profile_and_new_invoices_snapshot_it(): void
    {
        $profile = ['name' => 'Zaventra Counter Demo', 'invoice_title' => 'Counter invoice', 'footer' => 'Fictional demonstration'];
        $this->actingAs($this->user('north'))->post('/pos/settings/profile', $profile)->assertForbidden();
        $this->actingAs($this->user('admin'))->post('/pos/settings/profile', $profile)->assertRedirect();
        $this->assertDatabaseHas('counter_audit_logs',['event' => 'profile.updated']);
        $this->actingAs($this->user('north'))->post('/pos', $this->order())->assertRedirect();
        $invoice = Invoice::firstOrFail();
        $this->get(route('pos.document', [$invoice->id,'invoice']))->assertOk()
            ->assertSee('Zaventra Counter Demo')->assertSee('Counter invoice')->assertSee('Fictional demonstration');
    }

    public function test_private_delivery_code_is_authorized_and_only_the_hash_is_saved(): void
    {
        $this->actingAs($this->user('north'))->post('/pos', $this->order())->assertRedirect();
        $shipment = Shipment::firstOrFail();
        $url = route('shipments.issue_code', $shipment->id);
        $this->assertNull($shipment->delivery_otp);
        $this->post($url)->assertForbidden();
        $admin = $this->user('admin');
        $issue = $this->actingAs($admin)->post($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $code = $issue->viewData('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertSame($shipment->hashDeliveryCode($code), $shipment->fresh()->secure_delivery_code);
        $this->assertDatabaseHas('counter_audit_logs', ['event'=>'shipment.delivery_code_issued', 'employee_id'=>$admin->id]);
        $this->get('/track/'.$shipment->awb_number)->assertDontSee($code);

        $rider = $this->user('rider');
        app(\App\Services\DeliveryAssignmentService::class)->createRunSheet($admin->company_id, $rider->id, [$shipment->id], $rider->branch_id);
        $delivery = ['shipment_id'=>$shipment->id, 'recipient_name'=>'Fictional Recipient', 'recipient_relation'=>'Self', 'otp_code'=>$code];
        $this->actingAs($rider)->post('/delivery/record-delivery', $delivery)->assertRedirect();
        $this->assertSame('delivered', $shipment->fresh()->status);
        $this->assertNull($shipment->fresh()->secure_delivery_code);
    }

    public function test_usdt_metadata_migration_preserves_amounts_and_legacy_null_shipments(): void
    {
        $this->actingAs($this->user('north'));
        $this->post('/pos', $this->order())->assertRedirect();
        $second = $this->order();
        $second['reference_no'] = 'FIXTURE-REF-2';
        $this->post('/pos', $second)->assertRedirect();
        $this->assertDatabaseCount('shipments', 2);
        $invoices = Invoice::orderBy('id')->get();
        $shipments = Shipment::orderBy('id')->get();
        $amounts = [
            'invoices' => $invoices->mapWithKeys(fn ($row) => [$row->id => [$row->total_amount, $row->paid_amount]])->all(),
            'shipments' => $shipments->mapWithKeys(fn ($row) => [$row->id => $row->total_freight])->all(),
            'payments' => Payment::orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => $row->amount])->all(),
            'lines' => DB::table('journal_entry_lines')->orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => [$row->debit, $row->credit]])->all(),
        ];
        $company = $this->user('admin')->company;
        $settings = $company->settings;
        $settings['courier_pos']['currency'] = 'XTS';
        $company->update(['currency' => 'PKR', 'currency_symbol' => '₹', 'settings' => $settings]);
        $shipments[0]->update(['currency' => null]);
        $shipments[1]->update(['currency' => 'XTS']);
        $invoices[0]->update(['currency' => null]);
        $details = $invoices[1]->counter_details;
        $details['currency'] = 'XTS';
        $invoices[1]->update(['currency' => 'XTS', 'counter_details' => $details]);
        foreach (DB::table('ledger_accounts')->where('company_id', $company->id)->where('account_code', 'like', 'POS-%')->get() as $account) {
            DB::table('ledger_accounts')->where('id', $account->id)->update([
                'account_code' => str_replace('POS-USDT-', 'POS-XTS-', $account->account_code),
                'account_name' => preg_replace('/\AUSDT /', 'XTS ', $account->account_name),
            ]);
        }
        DB::table('journal_entries')->where('company_id', $company->id)->where('reference_type', 'like', 'pos_%')
            ->update(['description' => 'XTS POS ENTRY']);

        $migration = require database_path('migrations/2026_11_29_000000_normalize_currency_to_usdt.php');
        $migration->up();

        $this->assertNull(Shipment::findOrFail($shipments[0]->id)->currency);
        $this->assertSame('USDT', Shipment::findOrFail($shipments[1]->id)->currency);
        $this->assertSame(['USDT', 'USDT'], Invoice::orderBy('id')->pluck('currency')->all());
        $this->assertSame('USDT', Invoice::findOrFail($invoices[1]->id)->counter_details['currency']);
        $this->assertSame('USDT', $company->fresh()->settings['courier_pos']['currency']);
        $this->assertSame('USDT', $company->fresh()->currency);
        $this->assertSame('USDT', $company->fresh()->currency_symbol);
        $this->assertSame(0, DB::table('ledger_accounts')->where('company_id', $company->id)->where('account_code', 'like', 'POS-XTS-%')->count());
        $this->assertTrue(DB::table('journal_entries')->where('company_id', $company->id)->where('reference_type', 'like', 'pos_%')->where('description', 'USDT POS ENTRY')->exists());
        $this->assertSame($amounts['invoices'], Invoice::orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => [$row->total_amount, $row->paid_amount]])->all());
        $this->assertSame($amounts['shipments'], Shipment::orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => $row->total_freight])->all());
        $this->assertSame($amounts['payments'], Payment::orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => $row->amount])->all());
        $this->assertSame($amounts['lines'], DB::table('journal_entry_lines')->orderBy('id')->get()->mapWithKeys(fn ($row) => [$row->id => [$row->debit, $row->credit]])->all());
    }

    private function user(string $account): User
    {
        return User::where('email', $account.'@zaventra.test')->firstOrFail();
    }

    private function order(): array
    {
        $fields = [
            'branch_id' => Branch::where('code', 'NORTH')->value('id'),
            'destination_branch_id' => Branch::where('code', 'SOUTH')->value('id'),
            'category' => 'parcel', 'service_code' => 'standard', 'actual_weight' => '1.25',
            'checkout_token' => (string) Str::uuid(), 'documents_checked' => 1,
            'amount_received' => '12.30', 'payment_method' => 'card', 'reference_no' => 'FIXTURE-REF',
            'content_description' => 'Fictional samples',
            'sender_name' => 'Fictional Sender', 'sender_phone' => '5550101', 'sender_address' => '1 Sample Road',
            'sender_city' => 'Northport', 'sender_postal_code' => '10001', 'sender_country' => hash('sha256', 'demo republic'),
            'receiver_name' => 'Fictional Receiver', 'receiver_phone' => '5550102', 'receiver_address' => '2 Sample Road',
            'receiver_city' => 'Southwick', 'receiver_postal_code' => '10002', 'receiver_country' => hash('sha256', 'sample islands'),
        ];
        $quote = $this->postJson('/pos/quote', $fields)->assertOk()->json();

        return $fields + ['quote_token' => $quote['fingerprint']];
    }
}
