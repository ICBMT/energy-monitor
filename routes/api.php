<?php

use App\Http\Controllers\Api\Device\ActivateController;
use App\Http\Controllers\Api\Device\BatchMeasurementController;
use App\Http\Controllers\Api\Device\ChannelSyncController;
use App\Http\Controllers\Api\Device\CommissioningController;
use App\Http\Controllers\Api\Device\ConfigController;
use App\Http\Controllers\Api\Device\DeviceCommandController;
use App\Http\Controllers\Api\Device\HeartbeatController;
use App\Http\Controllers\Api\Device\MeasurementController;
use App\Http\Controllers\Api\Device\RegisterController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

// The prefix keeps activation attempts in their own rate-limit bucket: without
// it they share the counter of the authenticated device routes below and a
// meter that is polling for commands blocks its own re-activation.
Route::post('/device/activate', ActivateController::class)
    ->middleware('throttle:10,1,activate')
    ->name('api.device.activate');

Route::prefix('device')->middleware([AuthenticateDevice::class, 'throttle:120,1'])->group(function () {
    Route::post('/register', RegisterController::class)->name('api.device.register');
    Route::post('/measurements', [MeasurementController::class, 'store'])->name('api.device.measurements');
    Route::post('/measurements/batch', [BatchMeasurementController::class, 'store'])->name('api.device.measurements.batch');
    Route::post('/heartbeat', HeartbeatController::class)->name('api.device.heartbeat');
    Route::get('/config', ConfigController::class)->name('api.device.config');

    // Commissioning: the meter reports its pin table, calibration and raw
    // readings, and picks up the commands the panel queued for it.
    Route::post('/channels/sync', [ChannelSyncController::class, 'store'])->name('api.device.channels.sync');
    Route::post('/commissioning', [CommissioningController::class, 'store'])->name('api.device.commissioning');
    Route::get('/commands', [DeviceCommandController::class, 'index'])->name('api.device.commands.index');
    Route::post('/commands/{command}/result', [DeviceCommandController::class, 'result'])->name('api.device.commands.result');
});
