<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Hub;
use App\Models\PostalCode;
use App\Models\RateCard;
use App\Models\RateSlab;
use App\Models\ServiceZone;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LocalDemoSeeder extends Seeder
{
    public function run(): void
    {
        $password = config('app.demo_password');
        $isolatedStaging = app()->runningInConsole() && app()->environment('staging')
            && config('database.default') === 'mysql'
            && config('database.connections.mysql.database') === 'zaventra_stage'
            && config('database.connections.mysql.username') === 'zv_stage_app'
            && config('database.connections.mysql.host') === '127.0.0.1'
            && ! config('database.connections.mysql.url');

        if ((! app()->environment('local', 'testing') && ! $isolatedStaging) || ! is_string($password) || strlen($password) < 16) {
            throw new RuntimeException('Demo seeding requires an isolated development or staging database and a password of at least 16 characters.');
        }

        DB::transaction(function () use ($password): void {
            $company = Company::firstOrCreate(['code' => 'ZAV-DEMO'], ['name' => 'Zaventra Holdings']);
            $branches = [];
            foreach (['Northport' => 'NORTH', 'Southwick' => 'SOUTH'] as $city => $code) {
                $branch = Branch::firstOrCreate(['company_id' => $company->id, 'code' => $code], ['name' => $city.' Branch', 'city' => $city, 'country' => $code === 'NORTH' ? 'Demo Republic' : 'Sample Islands']);
                Hub::firstOrCreate(['company_id' => $company->id, 'code' => 'HUB-'.$code], ['branch_id' => $branch->id, 'name' => $city.' Hub', 'city' => $city]);
                $branches[$code] = $branch;
            }

            foreach (['admin' => 'admin', 'north' => 'operations', 'south' => 'operations', 'rider' => 'delivery_agent', 'finance' => 'accountant'] as $account => $role) {
                User::firstOrCreate(['email' => $account.'@zaventra.test'], [
                    'company_id' => $company->id,
                    'branch_id' => $branches[$account === 'south' ? 'SOUTH' : 'NORTH']->id,
                    'name' => ucfirst($account).' Demo',
                    'role' => $role,
                    'password' => $password,
                ]);
            }

            if (! isset($company->settings['courier_pos'])) {
                $countries = ['Demo Republic', 'Sample Islands'];
                $company->update(['settings' => [...($company->settings ?? []), 'courier_pos' => [
                    'currency' => 'USDT',
                    'countries' => collect($countries)->mapWithKeys(fn ($country) => [hash('sha256', strtolower($country)) => $country])->all(),
                    'services' => [
                        'standard' => ['code' => 'standard', 'label' => 'Standard courier', 'base' => '15.00', 'included' => '0.50', 'step' => '0.50', 'increment' => '5.00', 'fee' => '1.00', 'tax' => '0.00', 'days' => 2],
                        'priority' => ['code' => 'priority', 'label' => 'Priority courier', 'base' => '24.00', 'included' => '0.50', 'step' => '0.50', 'increment' => '7.00', 'fee' => '1.00', 'tax' => '0.00', 'days' => 1],
                    ],
                    'categories' => [
                        'parcel' => ['code' => 'parcel', 'label' => 'Parcel', 'fee' => '0.00', 'documents' => ['Demo sender declaration']],
                        'document' => ['code' => 'document', 'label' => 'Documents', 'fee' => '0.00', 'documents' => []],
                        'goods' => ['code' => 'goods', 'label' => 'Commercial goods', 'fee' => '2.00', 'documents' => ['Demo contents list']],
                    ],
                    'destinations' => [
                        $branches['NORTH']->id => ['branch_id' => $branches['NORTH']->id, 'fee' => '0.00', 'days' => 0, 'documents' => []],
                        $branches['SOUTH']->id => ['branch_id' => $branches['SOUTH']->id, 'fee' => '3.00', 'days' => 1, 'documents' => ['Demo destination checklist']],
                    ],
                    'methods' => [
                        'cash' => ['code' => 'cash', 'label' => 'Cash', 'reference' => false],
                        'card' => ['code' => 'card', 'label' => 'Card', 'reference' => true],
                        'transfer' => ['code' => 'transfer', 'label' => 'Bank transfer', 'reference' => true],
                    ],
                ]]]);
            }

            $zone = ServiceZone::firstOrCreate(['company_id' => $company->id, 'code' => 'DEMO'], ['name' => 'Demo service area']);
            foreach (['10001' => 'Northport', '10002' => 'Southwick'] as $postalCode => $city) {
                PostalCode::firstOrCreate(['code' => $postalCode], ['city' => $city, 'state' => 'Demo Region', 'zone_id' => $zone->id]);
            }
            $card = RateCard::firstOrCreate(['company_id' => $company->id, 'code' => 'DEMO'], ['name' => 'Local demo tariff', 'is_default' => true]);
            RateSlab::firstOrCreate(['rate_card_id' => $card->id, 'zone_from' => 'ANY', 'zone_to' => 'ANY'], [
                'base_weight_kg' => 0.5, 'base_rate' => 15, 'additional_weight_kg' => 0.5, 'additional_rate' => 5,
            ]);
        });
    }
}
