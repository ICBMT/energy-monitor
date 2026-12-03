<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run `php artisan schedule:run` every minute (cron) or `php artisan schedule:work`.
//
// The jobs are registered as closures instead of Schedule::command() on purpose:
// Schedule::command() looks for the PHP binary with proc_open() while the
// schedule is being defined, which fails on hosts that disable process functions.
$scheduled = static function (string $command): void {
    $exitCode = Artisan::call($command);

    Log::info('Scheduled command finished', [
        'command' => $command,
        'exit_code' => $exitCode,
        'output' => trim(Artisan::output()),
    ]);
};

Schedule::call(static fn () => $scheduled('energy:prune'))
    ->name('energy-prune')
    ->dailyAt('02:15')
    ->withoutOverlapping();

Schedule::call(static fn () => $scheduled('energy:backup'))
    ->name('energy-backup')
    ->dailyAt('02:45')
    ->withoutOverlapping();
