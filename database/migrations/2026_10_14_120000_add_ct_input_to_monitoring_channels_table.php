<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitoring_channels', function (Blueprint $table) {
            $table->unsignedTinyInteger('ct_input')->nullable()->after('name');
        });

        $deviceIds = DB::table('monitoring_channels')
            ->distinct()
            ->orderBy('device_id')
            ->pluck('device_id');

        foreach ($deviceIds as $deviceId) {
            $firstChannelId = DB::table('monitoring_channels')
                ->where('device_id', $deviceId)
                ->orderBy('id')
                ->value('id');

            if ($firstChannelId !== null) {
                DB::table('monitoring_channels')
                    ->where('id', $firstChannelId)
                    ->update(['ct_input' => 1]);
            }
        }

        Schema::table('monitoring_channels', function (Blueprint $table) {
            $table->unique(['device_id', 'ct_input']);
        });
    }

    public function down(): void
    {
        Schema::table('monitoring_channels', function (Blueprint $table) {
            $table->dropUnique(['device_id', 'ct_input']);
            $table->dropColumn('ct_input');
        });
    }
};
