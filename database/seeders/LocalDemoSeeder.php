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
        if (! app()->environment('local', 'testing') || ! is_string($password) || strlen($password) < 16) {
            throw new RuntimeException('Set DEMO_PASSWORD to at least 16 characters in a local or testing environment.');
        }

        DB::transaction(function () use ($password): void {
            $company = Company::firstOrCreate(['code' => 'ZAV-DEMO'], ['name' => 'Zaventra Holdings']);
            $branches = [];
            foreach (['Northport' => 'NORTH', 'Southwick' => 'SOUTH'] as $city => $code) {
                $branch = Branch::firstOrCreate(['company_id' => $company->id, 'code' => $code], ['name' => $city.' Branch', 'city' => $city]);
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
