<?php

use App\Http\Controllers\Api\Device\ActivateController;
use App\Http\Controllers\Api\Device\ConfigController;
use App\Http\Controllers\Api\Device\HeartbeatController;
use App\Http\Controllers\Api\Device\MeasurementController;
use App\Http\Controllers\Api\Device\RegisterController;
use App\Http\Middleware\AuthenticateDevice;
use Illuminate\Support\Facades\Route;

Route::post('/device/activate', ActivateController::class)
    ->middleware('throttle:10,1')
    ->name('api.device.activate');

Route::prefix('device')->middleware([AuthenticateDevice::class, 'throttle:120,1'])->group(function () {
    Route::post('/register', RegisterController::class)->name('api.device.register');
    Route::post('/measurements', [MeasurementController::class, 'store'])->name('api.device.measurements');
    Route::post('/heartbeat', HeartbeatController::class)->name('api.device.heartbeat');
    Route::get('/config', ConfigController::class)->name('api.device.config');
});
