<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotency keys for batched measurement uploads. A bridge that retries a
        // batch after a timeout gets the original result instead of duplicate rows.
        Schema::create('device_ingest_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('batch_id', 64);
            $table->unsignedSmallInteger('measurement_count');
            $table->timestamp('recorded_at');
            $table->json('measurement_ids');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['device_id', 'batch_id']);
        });

        // Commissioning commands queued in the panel and executed by the bridge
        // over the meter's serial link.
        Schema::create('device_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32);
            $table->json('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->json('output')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['device_id', 'status', 'requested_at']);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->json('commissioning_snapshot')->nullable()->after('wifi_rssi');
            $table->timestamp('commissioning_at')->nullable()->after('commissioning_snapshot');
        });

        // Sample counts make the running averages in the energy rollups exact
        // instead of weighting every new reading the same as the whole history.
        Schema::table('energy_hourly', function (Blueprint $table) {
            $table->unsignedInteger('sample_count')->default(0)->after('max_power');
        });

        Schema::table('energy_daily', function (Blueprint $table) {
            $table->unsignedInteger('sample_count')->default(0)->after('peak_power');
        });
    }

    public function down(): void
    {
        Schema::table('energy_daily', function (Blueprint $table) {
            $table->dropColumn('sample_count');
        });

        Schema::table('energy_hourly', function (Blueprint $table) {
            $table->dropColumn('sample_count');
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['commissioning_snapshot', 'commissioning_at']);
        });

        Schema::dropIfExists('device_commands');
        Schema::dropIfExists('device_ingest_batches');
    }
};
