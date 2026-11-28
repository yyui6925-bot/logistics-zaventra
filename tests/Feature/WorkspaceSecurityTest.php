<?php

namespace Tests\Feature;

use App\Models\AwbSequence;
use App\Models\Company;
use App\Models\Customer;
use App\Models\HubScan;
use App\Models\Manifest;
use App\Models\Shipment;
use App\Models\User;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkspaceSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
    }

    public function test_demo_bypass_is_gone_and_blocked_users_cannot_log_in(): void
    {
        $this->get('/quick-login/admin')->assertNotFound();
        $this->get('/login')->assertDontSee('quick-login')->assertDontSee('Password: <code', false);
        $admin = $this->user('admin');
        $admin->update(['status' => 'blocked']);

        $this->post('/login', ['email' => $admin->email, 'password' => 'fictional-test-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($admin)->get('/dashboard')->assertForbidden();
    }

    public function test_admin_dashboard_aggregates_respect_the_branch_filter(): void
    {
        $admin = $this->user('admin');
        $otherBranch = $this->user('south')->branch_id;
        $shipment = [
            'company_id' => $admin->company_id,
            'sender_name' => 'Fictional Sender',
            'sender_phone' => '5550101',
            'sender_address' => '1 Sample Lane',
            'sender_city' => 'Northport',
            'sender_postal_code' => '10001',
            'receiver_name' => 'Fictional Recipient',
            'receiver_phone' => '5550102',
            'receiver_address' => '2 Sample Lane',
            'receiver_city' => 'Southwick',
            'receiver_postal_code' => '10002',
            'payment_status' => 'paid',
        ];

        Shipment::create($shipment + [
            'awb_number' => 'DASHBOARD-NORTH',
            'branch_id' => $admin->branch_id,
            'status' => 'booked',
            'total_freight' => 100,
        ]);
        Shipment::create($shipment + [
            'awb_number' => 'DASHBOARD-SOUTH',
            'branch_id' => $otherBranch,
            'status' => 'delivered',
            'total_freight' => 250,
            'delivered_at' => now()->subHour(),
            'estimated_delivery_at' => now()->addHour(),
        ]);

        $this->actingAs($admin)->get('/dashboard')
            ->assertOk()
            ->assertViewHas('totalShipments', 2)
            ->assertViewHas('bookedCount', 1)
            ->assertViewHas('deliveredCount', 1)
            ->assertViewHas('deliverySuccessRate', 100.0)
            ->assertViewHas('totalRevenue', fn ($value) => (float) $value === 350.0);

        $this->get('/dashboard?branch_id='.$admin->branch_id)
            ->assertOk()
            ->assertViewHas('totalShipments', 1)
            ->assertViewHas('bookedCount', 1)
            ->assertViewHas('deliveredCount', 0)
            ->assertViewHas('deliverySuccessRate', null)
            ->assertViewHas('totalRevenue', fn ($value) => (float) $value === 100.0);
    }

    public function test_booking_retries_use_the_same_awb_and_skip_an_occupied_sequence(): void
    {
        $operator = $this->user('north');
        $this->actingAs($operator);
        $payload = $this->booking();
        $this->post('/shipments', $payload)->assertRedirect();
        $first = Shipment::firstOrFail();
        $this->post('/shipments', $payload)->assertRedirect(route('shipments.show', $first->id));
        $this->post('/shipments', array_replace($payload, ['actual_weight' => 3]))
            ->assertConflict();

        AwbSequence::query()->update(['next_number' => 100001]);
        $this->post('/shipments', $this->booking())->assertRedirect();
        $this->assertDatabaseCount('shipments', 2);
        $shipment = Shipment::latest('id')->firstOrFail();
        $this->assertNotSame($first->awb_number, $shipment->awb_number);
        $this->assertEquals($operator->branch_id, $shipment->branch_id);
        $this->assertEquals($operator->branch_id, $shipment->originHub->branch_id);
        $this->assertEquals($this->user('south')->branch_id, $shipment->destinationHub->branch_id);
        $this->assertSame('pending', $shipment->payment_status);
        $this->get(route('shipments.label', $shipment->id))->assertOk()->assertSee('data:image/png;base64,');
        $this->get(route('shipments.invoice', $shipment->id))->assertOk();
        $this->get('/track/'.$shipment->awb_number)->assertOk()->assertDontSee('Fictional Recipient');
        $this->get('/track/'.$shipment->reference_number)->assertOk()->assertDontSee($shipment->awb_number);
    }

    public function test_workspace_enforces_company_role_branch_and_rider_assignment(): void
    {
        $north = $this->user('north');
        $south = $this->user('south');
        $this->actingAs($north)->post('/shipments', $this->booking())->assertRedirect();
        $shipment = Shipment::firstOrFail();

        $this->get('/billing/invoices')->assertForbidden();
        $this->post('/shipments', $this->booking() + ['branch_id' => $south->branch_id])->assertForbidden();
        $this->post(route('shipments.update_status', $shipment->id), ['status' => 'delivered'])->assertSessionHasErrors('status');

        $this->actingAs($south)->get(route('shipments.show', $shipment->id))->assertNotFound();
        $this->get('/shipments')->assertOk()->assertDontSee($shipment->awb_number);
        $this->actingAs($this->user('rider'))->post('/delivery/record-delivery', ['shipment_id' => $shipment->id])->assertForbidden();

        $company = Company::create(['name' => 'Separate Company', 'code' => 'OTHER']);
        $other = User::factory()->create(['company_id' => $company->id, 'role' => 'admin', 'status' => 'active']);
        $this->actingAs($other)->get(route('shipments.show', $shipment->id))->assertNotFound();
    }

    public function test_merchant_only_sees_its_shipments_and_cannot_enter_finance(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin)->post('/shipments', $this->booking() + ['branch_id' => $admin->branch_id])->assertRedirect();
        $shipment = Shipment::firstOrFail();
        $merchant = User::factory()->create(['company_id' => $admin->company_id, 'role' => 'merchant', 'status' => 'active']);
        $this->actingAs($merchant)->get('/portal')->assertNotFound();
        $customer = Customer::create([
            'company_id' => $admin->company_id, 'user_id' => $merchant->id,
            'customer_type' => 'merchant', 'account_number' => 'FICTIONAL',
            'name' => 'Fictional Merchant', 'email' => 'merchant@fictional.test', 'phone' => '5550100',
        ]);
        $this->get('/portal')->assertOk()->assertDontSee($shipment->awb_number);
        $this->get(route('shipments.label', $shipment->id))->assertNotFound();
        $this->get('/billing/ledger')->assertForbidden();
        $this->post('/shipments', $this->booking() + ['branch_id' => $admin->branch_id])->assertRedirect();
        $this->assertDatabaseHas('shipments', ['customer_id' => $customer->id]);
    }

    public function test_manifest_dispatch_and_receipt_require_the_respective_branches(): void
    {
        $this->actingAs($this->user('north'))->post('/shipments', $this->booking())->assertRedirect();
        $shipment = Shipment::firstOrFail();
        $scan = ['hub_id' => $shipment->origin_hub_id, 'awb_number' => $shipment->awb_number];
        $this->post('/hubs/inbound', $scan)->assertRedirect();
        $this->post('/hubs/inbound', $scan)->assertRedirect();
        $this->assertSame(1, HubScan::where('shipment_id', $shipment->id)->count());

        $this->post('/manifests', [
            'source_hub_id' => $shipment->origin_hub_id,
            'destination_hub_id' => $shipment->destination_hub_id,
            'shipment_ids' => [$shipment->id],
        ])->assertRedirect();

        $manifest = Manifest::firstOrFail();
        $this->post(route('manifests.receive', $manifest->id))->assertForbidden();
        $this->post(route('manifests.dispatch', $manifest->id))->assertRedirect();
        $this->post(route('manifests.dispatch', $manifest->id))->assertConflict();
        $this->assertSame('in_transit', $shipment->fresh()->status);

        $this->actingAs($this->user('south'))->post(route('manifests.dispatch', $manifest->id))->assertForbidden();
        $this->get(route('manifests.show', $manifest->id))->assertOk()->assertSee($shipment->awb_number);
        $this->post(route('manifests.receive', $manifest->id))->assertRedirect();
        $this->assertEquals($shipment->destination_hub_id, $shipment->fresh()->current_hub_id);
        $this->get(route('shipments.show', $shipment->id))->assertOk();
    }

    public function test_booking_api_rejects_requests_without_a_valid_merchant_key(): void
    {
        $this->postJson('/api/v1/shipments/book', $this->booking())->assertUnauthorized();
        $this->postJson('/api/v1/shipments/book', $this->booking(), ['X-API-KEY' => 'invalid'])->assertUnauthorized();
        $this->postJson('/api/v1/rates/calculate')->assertUnauthorized();
        $this->assertDatabaseCount('shipments', 0);
    }

    private function user(string $account): User
    {
        return User::where('email', $account.'@zaventra.test')->firstOrFail();
    }

    private function booking(): array
    {
        return [
            'booking_token' => (string) Str::uuid(),
            'reference_number' => 'PRIVATE-REFERENCE',
            'service_type' => 'standard', 'payment_type' => 'prepaid',
            'sender_name' => 'Fictional Sender', 'sender_phone' => '5550101',
            'sender_address' => '1 Sample Lane', 'sender_city' => 'Northport', 'sender_postal_code' => '10001',
            'receiver_name' => 'Fictional Recipient', 'receiver_phone' => '5550102',
            'receiver_address' => '2 Sample Lane', 'receiver_city' => 'Southwick', 'receiver_postal_code' => '10002',
            'content_description' => 'Sample parcel', 'actual_weight' => 1.25,
        ];
    }
}
