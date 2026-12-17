<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('name', ['phase-one', 'staff-otp'])
            ->whereIn('tokenable_id', DB::table('users')->select('id')
                ->where('role', 'salesperson')
                ->where('active', true))
            ->where('expires_at', '>', now())
            ->update(['expires_at' => null]);
    }

    public function down(): void
    {
        // The old expiry timestamps cannot be reconstructed after conversion.
    }
};
