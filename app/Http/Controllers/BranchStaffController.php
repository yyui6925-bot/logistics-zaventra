<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchStaffController extends Controller
{
    private const ROLES = ['operations', 'branch_manager', 'hub_manager', 'accountant', 'delivery_agent'];

    public function index(Request $request)
    {
        $company = $request->user()->company_id;
        $staff = User::where('company_id', $company)->whereIn('role', self::ROLES)->with('branch')->orderBy('name')->get();
        $branches = Branch::where('company_id', $company)->where('status', 'active')->orderBy('name')->get();

        return view('pos.staff', ['staff' => $staff, 'branches' => $branches, 'roles' => self::ROLES]);
    }

    public function save(Request $request, ?int $id = null)
    {
        $actor = $request->user();
        $user = $id ? User::where('company_id', $actor->company_id)->whereIn('role', self::ROLES)->findOrFail($id)
            : new User(['company_id' => $actor->company_id]);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('company_id', $actor->company_id)->where('status', 'active')->whereNull('deleted_at')],
            'role' => ['required', Rule::in(self::ROLES)],
            'status' => 'required|in:active,blocked',
            'password' => [$id ? 'nullable' : 'required', 'string', 'min:16', 'max:72'],
        ]);
        DB::transaction(function () use ($actor, $user, $data): void {
            Company::lockForUpdate()->findOrFail($actor->company_id);
            $changes = $data;
            if (empty($changes['password'])) {
                unset($changes['password']);
            }
            $previous = $user->only(['branch_id', 'role', 'status']);
            $user->fill($changes)->save();
            if ($user->wasChanged(['password', 'status', 'branch_id', 'role'])) {
                $user->setRememberToken(null);
                $user->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->tokens()->delete();
            }
            DB::table('counter_audit_logs')->insert([
                'company_id' => $actor->company_id, 'employee_id' => $actor->id, 'event' => 'staff.saved',
                'details' => json_encode(['user_id' => $user->id, 'before' => $previous, 'after' => $user->only(['branch_id', 'role', 'status'])], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 5);

        return back()->with('success', 'Staff access saved.');
    }
}
