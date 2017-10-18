<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')->whereRaw('substr(api_key, 1, 8) = ?', ['trl_key_'])
            ->update(['api_key' => null, 'api_secret' => null]);

        DB::table('users')->where(fn ($query) => $query->where('email', 'like', '%@thrumble.logistics')
            ->orWhere('email', 'merchant@fashionnova.demo'))->orderBy('id')
            ->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    if (Hash::check('password', $user->password)) {
                        DB::table('users')->where('id', $user->id)
                            ->update(['password' => Hash::make(Str::random(48)), 'remember_token' => null]);
                        DB::table('sessions')->where('user_id', $user->id)->delete();
                        DB::table('personal_access_tokens')->where('tokenable_type', 'App\\Models\\User')
                            ->where('tokenable_id', $user->id)->delete();
                    }
                }
            });
    }

    public function down(): void
    {
        // Revoked credentials must be reissued by an administrator.
    }
};
