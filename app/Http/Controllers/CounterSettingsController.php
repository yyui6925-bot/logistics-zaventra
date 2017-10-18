<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Hub;
use App\Services\CounterCheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CounterSettingsController extends Controller
{
    public function edit(Request $request)
    {
        $company = $request->user()->company;
        $settings = CounterCheckoutService::configuration($company);
        $branches = Branch::where('company_id', $company->id)->where('status', 'active')->orderBy('name')->get();

        $profile = $company->settings['counter_profile'] ?? [];

        return view('pos.settings', compact('settings', 'branches', 'profile'));
    }

    public function profile(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'address' => 'nullable|string|max:255',
            'invoice_title' => 'nullable|string|max:80', 'receipt_title' => 'nullable|string|max:80',
            'footer' => 'nullable|string|max:255',
            'logo' => 'nullable|file|image|mimes:jpg,jpeg,png|max:512|dimensions:max_width=2000,max_height=2000',
        ]);
        $actor = $request->user();
        $file = $request->file('logo');
        $logo = null;
        if ($file) {
            $bytes = $file->get();
            $extension = $file->getMimeType() === 'image/png' ? 'png' : 'jpg';
            $logo = 'counter-logos/'.$actor->company_id.'/'.hash('sha256', $bytes).'.'.$extension;
            abort_unless(Storage::disk('local')->put($logo, $bytes), 500, 'Logo could not be stored.');
        }
        unset($data['logo']);
        DB::transaction(function () use ($actor, $data, $logo): void {
            $company = Company::lockForUpdate()->findOrFail($actor->company_id);
            $settings = $company->settings ?? [];
            $profile = [...($settings['counter_profile'] ?? []), ...$data];
            if ($logo) {
                $profile['logo'] = $logo;
            }
            $company->update(['settings' => [...$settings, 'counter_profile' => $profile]]);
            DB::table('counter_audit_logs')->insert([
                'company_id' => $company->id, 'employee_id' => $actor->id, 'event' => 'profile.updated',
                'details' => json_encode($profile, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }, 5);

        return back()->with('success', 'Counter branding and print settings saved.');
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'currency' => 'required|regex:/\A[A-Z]{3}\z/',
            'countries' => 'required|array|min:1|max:100',
            'countries.*' => 'required|string|max:80',
            'services' => 'required|array|min:1|max:25',
            'services.*.code' => 'required|alpha_dash:ascii|max:32|distinct',
            'services.*.label' => 'required|string|max:80',
            'services.*.base' => ['required', 'numeric', 'min:0.01', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.included' => ['required', 'numeric', 'min:0', 'max:500', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.step' => ['required', 'numeric', 'min:0.05', 'max:500', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.increment' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.fee' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.tax' => ['required', 'numeric', 'min:0', 'max:100', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'services.*.days' => 'required|integer|min:0|max:365',
            'categories' => 'required|array|min:1|max:25',
            'categories.*.code' => 'required|alpha_dash:ascii|max:32|distinct',
            'categories.*.label' => 'required|string|max:80',
            'categories.*.fee' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'categories.*.documents' => 'nullable|string|max:500',
            'methods' => 'required|array|min:1|max:25',
            'methods.*.code' => 'required|alpha_dash:ascii|max:32|distinct',
            'methods.*.label' => 'required|string|max:80',
            'methods.*.reference' => 'required|boolean',
            'methods.*.cash' => 'nullable|boolean',
            'destinations' => 'required|array|min:1|max:100',
            'destinations.*.branch_id' => ['required', 'integer', 'distinct', Rule::exists('branches', 'id')->where('company_id', $request->user()->company_id)->where('status', 'active')->whereNull('deleted_at')],
            'destinations.*.fee' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'destinations.*.days' => 'required|integer|min:0|max:365',
            'destinations.*.documents' => 'nullable|string|max:500',
            'origins' => 'nullable|array|max:100',
            'origins.*.branch_id' => ['required', 'integer', 'distinct', Rule::exists('branches', 'id')->where('company_id', $request->user()->company_id)->where('status', 'active')->whereNull('deleted_at')],
            'origins.*.fee' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'routes' => 'nullable|array|max:100',
            'routes.*.origin_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('company_id', $request->user()->company_id)->where('status', 'active')->whereNull('deleted_at')],
            'routes.*.destination_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('company_id', $request->user()->company_id)->where('status', 'active')->whereNull('deleted_at')],
            'routes.*.fee' => ['required', 'numeric', 'min:0', 'max:10000', 'regex:/\A\d+(\.\d{1,2})?\z/'],
            'routes.*.days' => 'required|integer|min:0|max:365',
            'routes.*.documents' => 'nullable|string|max:500',
        ]);
        $routes = collect($data['routes'] ?? [])->keyBy(fn (array $row) => $row['origin_id'].'-'.$row['destination_id']);
        if ($routes->count() !== count($data['routes'] ?? [])) {
            throw ValidationException::withMessages(['routes' => 'Each origin and destination pair can appear only once.']);
        }
        $settings = [
            'currency' => $data['currency'],
            'countries' => collect($data['countries'])->mapWithKeys(fn (string $country) => [hash('sha256', mb_strtolower($country)) => $country])->all(),
            'services' => collect($data['services'])->keyBy('code')->all(),
            'categories' => collect($data['categories'])->keyBy('code')->map($this->documents(...))->all(),
            'methods' => collect($data['methods'])->keyBy('code')->all(),
            'origins' => collect($data['origins'] ?? [])->keyBy('branch_id')->all(),
            'routes' => $routes->map($this->documents(...))->all(),
            'destinations' => collect($data['destinations'])->keyBy('branch_id')->map($this->documents(...))->all(),
        ];

        DB::transaction(function () use ($request, $settings): void {
            $company = Company::lockForUpdate()->findOrFail($request->user()->company_id);
            $company->update(['settings' => [...($company->settings ?? []), 'courier_pos' => $settings]]);
            DB::table('counter_audit_logs')->insert(['company_id' => $company->id, 'employee_id' => $request->user()->id, 'event' => 'settings.updated', 'details' => json_encode($settings, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        }, 5);

        return back()->with('success', 'Counter settings saved.');
    }

    public function branch(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|integer',
            'name' => 'required|string|max:80',
            'code' => 'required|alpha_dash:ascii|max:20',
            'city' => 'required|string|max:80',
            'country' => 'required|string|max:80',
        ]);
        $companyId = $request->user()->company_id;
        DB::transaction(function () use ($data, $companyId, $request): void {
            Company::lockForUpdate()->findOrFail($companyId);
            $id = $data['branch_id'] ?? null;
            $branch = $id ? Branch::where('company_id', $companyId)->findOrFail($id) : new Branch(['company_id' => $companyId]);
            if (Branch::withTrashed()->where('company_id', $companyId)->where('code', $data['code'])->where('id', '!=', $id ?? 0)->exists()) {
                throw ValidationException::withMessages(['code' => 'This company already uses that branch code.']);
            }
            $branch->fill(collect($data)->only(['name', 'code', 'city', 'country'])->all())->save();
            DB::table('counter_audit_logs')->insert(['company_id' => $companyId, 'employee_id' => $request->user()->id, 'event' => 'branch.saved', 'details' => json_encode([...$data, 'branch_id' => $branch->id], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            if (! Hub::where('company_id', $companyId)->where('branch_id', $branch->id)->exists()) {
                Hub::create(['company_id' => $companyId, 'branch_id' => $branch->id, 'code' => 'COUNTER-'.$branch->id, 'name' => $branch->name, 'city' => $branch->city]);
            }
        }, 5);

        return back()->with('success', 'Branch saved.');
    }

    private function documents(array $row): array
    {
        $row['documents'] = array_values(array_filter(array_map('trim', explode("\n", $row['documents'] ?? ''))));

        return $row;
    }
}
