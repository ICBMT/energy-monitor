<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('timezone')->default('UTC');
            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['company_id']);
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('device_uuid')->unique();
            $table->string('device_token')->unique();
            $table->string('name');
            $table->string('status')->default('offline');
            $table->string('firmware_version')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->integer('wifi_rssi')->nullable();
            $table->timestamps();

            $table->index(['site_id', 'status']);
            $table->index('last_seen_at');
        });

        Schema::create('monitoring_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('ac_power');
            $table->decimal('ct_ratio', 10, 2)->default(1);
            $table->decimal('calibration_factor', 10, 4)->default(1);
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['device_id', 'name']);
            $table->index(['device_id', 'enabled']);
        });

        Schema::create('measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained('monitoring_channels')->cascadeOnDelete();
            $table->decimal('voltage', 10, 3)->nullable();
            $table->decimal('current', 10, 4)->nullable();
            $table->decimal('power', 12, 3)->nullable();
            $table->decimal('power_factor', 5, 4)->nullable();
            $table->decimal('energy_wh', 14, 3)->nullable();
            $table->decimal('min_voltage', 10, 3)->nullable();
            $table->decimal('max_voltage', 10, 3)->nullable();
            $table->decimal('min_current', 10, 4)->nullable();
            $table->decimal('max_current', 10, 4)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->index(['device_id', 'recorded_at']);
            $table->index(['channel_id', 'recorded_at']);
            $table->index('recorded_at');
        });

        Schema::create('energy_hourly', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained('monitoring_channels')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('hour');
            $table->decimal('avg_power', 12, 3)->nullable();
            $table->decimal('max_power', 12, 3)->nullable();
            $table->decimal('energy_kwh', 14, 6)->default(0);
            $table->timestamps();

            $table->unique(['device_id', 'channel_id', 'date', 'hour'], 'energy_hourly_unique');
            $table->index(['channel_id', 'date']);
        });

        Schema::create('energy_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->constrained('monitoring_channels')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('energy_kwh', 14, 6)->default(0);
            $table->decimal('peak_power', 12, 3)->nullable();
            $table->decimal('avg_power', 12, 3)->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'channel_id', 'date'], 'energy_daily_unique');
            $table->index(['channel_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('energy_daily');
        Schema::dropIfExists('energy_hourly');
        Schema::dropIfExists('measurements');
        Schema::dropIfExists('monitoring_channels');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('sites');
        Schema::dropIfExists('companies');
    }
};
