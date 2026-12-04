<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\StandThreshold;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('stand_thresholds')->insertOrIgnore([
            'id' => StandThreshold::ID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_settings')->insertOrIgnore([
            'id' => AppSetting::ID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
