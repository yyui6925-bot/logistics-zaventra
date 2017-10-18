<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Hub;
use App\Models\Manifest;
use App\Models\ParcelMovement;
use App\Models\User;
use App\Services\ShipmentBookingService;
use Database\Seeders\LocalDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ParcelInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanned_transfer_moves_custody_once_and_reconciles_both_branches(): void
    {
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
        $north = User::where('email', 'north@zaventra.test')->firstOrFail();
        $south = User::where('email', 'south@zaventra.test')->firstOrFail();
        $shipment = app(ShipmentBookingService::class)->book([
            'company_id' => $north->company_id, 'branch_id' => $north->branch_id,
            'sender_name' => 'Demo sender', 'sender_phone' => '5550100', 'sender_address' => '1 Sample Street',
            'sender_city' => 'Northport', 'sender_postal_code' => '10001',
            'receiver_name' => 'Demo receiver', 'receiver_phone' => '5550101', 'receiver_address' => '2 Sample Street',
            'receiver_city' => 'Southwick', 'receiver_postal_code' => '10002',
        ]);
        $receive = ['action' => 'receive', 'branch_id' => $north->branch_id, 'awb_number' => $shipment->awb_number];
        $dispatch = array_replace($receive, ['action' => 'dispatch', 'destination_branch_id' => $south->branch_id]);
        $this->actingAs($north)->post('/pos/inventory/scan', $dispatch)->assertConflict();
        $this->post('/pos/inventory/scan', $receive)->assertRedirect();
        $this->post('/pos/inventory/scan', $receive)->assertRedirect();
        $this->post('/pos/inventory/scan', $dispatch)->assertRedirect();
        $this->post('/pos/inventory/scan', $dispatch)->assertRedirect();
        $this->assertDatabaseCount('manifests', 1);
        $this->assertSame('in_transit', $shipment->fresh()->status);
        $this->assertEquals(0, ParcelMovement::where('branch_id', $north->branch_id)->sum('quantity_delta'));
        $this->get('/pos/inventory?branch='.$south->branch_id)->assertForbidden();
        $this->post('/pos/inventory/scan', array_replace($receive, ['branch_id' => $south->branch_id]))->assertForbidden();
        $this->post('/pos/inventory/scan', $receive)->assertConflict();

        $this->actingAs($south)->post('/pos/inventory/scan', array_replace($receive, ['branch_id' => $south->branch_id]))->assertRedirect();
        $this->post('/pos/inventory/scan', array_replace($receive, ['branch_id' => $south->branch_id]))->assertRedirect();
        $this->assertSame('received', Manifest::firstOrFail()->status);
        $this->assertEquals(1, ParcelMovement::where('branch_id', $south->branch_id)->sum('quantity_delta'));
        $this->assertDatabaseCount('parcel_movements', 3);
        $this->assertDatabaseHas('parcel_movements', ['kind' => 'received_at_hub', 'branch_id' => $south->branch_id, 'employee_id' => $south->id]);
        $this->get('/pos/inventory')->assertOk()->assertSee($shipment->awb_number);
        $this->get('/pos/inventory?csv=1')->assertOk()->assertDownload('parcel-movements.csv');
        $this->post('/pos/inventory/exception', ['branch_id'=>$south->branch_id, 'kind'=>'missing', 'notes'=>'Fictional exception', 'awb_number'=>$shipment->awb_number])->assertForbidden();

        $admin = User::where('email', 'admin@zaventra.test')->firstOrFail();
        $this->actingAs($admin)->post('/pos/inventory/exception', ['branch_id'=>$south->branch_id, 'kind'=>'missing', 'notes'=>'Fictional exception', 'awb_number'=>$shipment->awb_number])->assertRedirect();
        $this->assertEquals(0, ParcelMovement::where('branch_id', $south->branch_id)->sum('quantity_delta'));
        $this->assertSame('missing', $shipment->fresh()->status);
    }

    public function test_admin_can_create_branch_and_assign_staff_with_audit(): void
    {
        config(['app.demo_password' => 'fictional-test-password']);
        $this->seed(LocalDemoSeeder::class);
        $admin = User::where('email', 'admin@zaventra.test')->firstOrFail();
        $other = User::where('email', 'north@zaventra.test')->firstOrFail();

        $this->actingAs($other)->get('/pos/staff')->assertForbidden();
        $this->actingAs($admin)->get('/pos/staff')->assertOk();
        $this->post('/pos/settings/branches', ['name'=>'East Sample', 'code'=>'EAST', 'city'=>'East Sample', 'country'=>'Demo Republic'])->assertRedirect();
        $branch = Branch::where('code','EAST')->firstOrFail();
        $this->assertTrue(Hub::where('branch_id', $branch->id)->exists());
        $this->post('/pos/staff', [
            'name'=>'Sample Staff', 'email'=>'staff@example.test', 'branch_id'=>$branch->id,
            'role'=>'operations', 'status'=>'active', 'password'=>'fictional-staff-password',
        ])->assertRedirect();
        $this->assertDatabaseHas('users', ['email'=>'staff@example.test', 'branch_id'=>$branch->id]);
        $this->assertDatabaseHas('counter_audit_logs', ['employee_id'=>$admin->id, 'event'=>'staff.saved']);
    }
}
