<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Existing saved coverage_figures selections that included "allocated" previously
     * displayed "Allocated for the day" alongside "Allocated this month".
     * Add "allocated_today" to those pre-existing rows so upgrading does not silently
     * hide daily allocations, while future admin saves can toggle each figure independently.
     */
    public function up(): void
    {
        $rows = DB::table('target_rules')
            ->where('key', 'coverage_figures')
            ->orderBy('id')
            ->get(['id', 'value']);

        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->value, true);
            if (! is_array($decoded)
                || ! in_array('allocated', $decoded, true)
                || in_array('allocated_today', $decoded, true)) {
                continue;
            }

            $updated = [];
            foreach ($decoded as $item) {
                $updated[] = $item;
                if ($item === 'allocated') {
                    $updated[] = 'allocated_today';
                }
            }

            DB::table('target_rules')
                ->where('id', $row->id)
                ->update(['value' => json_encode($updated)]);
        }
    }

    public function down(): void
    {
        // Pre-existing saved selections cannot be distinguished from later explicit admin choices.
    }
};
