<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('devices') || ! Schema::hasTable('monitoring_channels')) {
            return;
        }

        $releasedIds = DB::table('devices')
            ->where(function ($query): void {
                $query->where('is_released', true)
                    ->orWhereNull('company_id')
                    ->orWhereNull('site_id')
                    ->orWhereNull('claimed_at');
            })
            ->pluck('id');

        if ($releasedIds->isEmpty()) {
            return;
        }

        // Channel FKs cascade to measurements / energy tables.
        DB::table('monitoring_channels')->whereIn('device_id', $releasedIds)->delete();
    }

    public function down(): void
    {
        // Irreversible data cleanup.
    }
};
