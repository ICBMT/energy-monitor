<?php

use App\Http\Controllers\Admin\ChannelController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceCommissioningController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\DeviceProvisionController;
use App\Http\Controllers\Admin\HistoryController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('dashboard/live', [DashboardController::class, 'live'])->name('dashboard.live');
    Route::get('history', HistoryController::class)->name('history');
    Route::delete('history', [HistoryController::class, 'destroy'])->name('history.destroy');
    Route::get('channels', [ChannelController::class, 'index'])->name('channels.index');
    Route::post('channels', [ChannelController::class, 'store'])->name('channels.store');
    Route::patch('channels/{channel}', [ChannelController::class, 'update'])->name('channels.update');
    Route::delete('channels/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy');

    Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
    Route::post('devices/claim', [DeviceController::class, 'store'])->name('devices.claim');
    Route::get('devices/provision', [DeviceProvisionController::class, 'index'])->name('devices.provision');
    Route::post('devices/provision', [DeviceProvisionController::class, 'store'])->name('devices.provision.store');
    Route::get('devices/{device}', [DeviceController::class, 'show'])->name('devices.show');
    Route::get('devices/{device}/commissioning', [DeviceCommissioningController::class, 'show'])->name('devices.commissioning');
    Route::post('devices/{device}/commands', [DeviceCommissioningController::class, 'storeCommand'])->name('devices.commands.store');
    Route::delete('devices/{device}/commands/{command}', [DeviceCommissioningController::class, 'destroyCommand'])->name('devices.commands.destroy');
    Route::patch('devices/{device}/reporting', [DeviceCommissioningController::class, 'updateReporting'])->name('devices.reporting.update');
    Route::post('devices/{device}/reveal-claim-code', [DeviceController::class, 'revealClaimCode'])
        ->name('devices.reveal-claim-code');
    Route::post('devices/{device}/reveal-token', [DeviceController::class, 'revealToken'])
        ->name('devices.reveal-token');
    Route::post('devices/{device}/regenerate-claim-code', [DeviceController::class, 'regenerateClaimCode'])
        ->name('devices.regenerate-claim-code');
    Route::post('devices/{device}/regenerate-token', [DeviceController::class, 'regenerateToken'])
        ->name('devices.regenerate-token');
    Route::post('devices/{device}/release', [DeviceController::class, 'release'])
        ->name('devices.release');
    Route::delete('devices/{device}/data', [DeviceController::class, 'clearData'])
        ->name('devices.clear-data');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
