<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The minimum a fresh install needs to sign in: one company, one site and one
 * admin user. This is what `php artisan db:seed` runs.
 */
class BootstrapSeeder extends Seeder
{
    public function run(): void
    {
        $email = trim((string) env('ADMIN_EMAIL', ''));
        $password = (string) env('ADMIN_PASSWORD', '');
        $production = app()->environment('production');

        if ($production && ($email === '' || $password === '')) {
            throw new RuntimeException(
                'Set ADMIN_EMAIL and ADMIN_PASSWORD in .env before seeding a production install. '
                .'A production admin must not be created with a default password.',
            );
        }

        $email = $email !== '' ? $email : 'admin@energy.local';
        $password = $password !== '' ? $password : 'password';

        $company = Company::query()->firstOrCreate([
            'name' => (string) env('COMPANY_NAME', 'Acme Energy'),
        ]);

        $site = Site::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'name' => (string) env('SITE_NAME', 'Main Facility'),
            ],
            [
                'timezone' => (string) env('SITE_TIMEZONE', 'UTC'),
            ],
        );

        $admin = User::query()->firstOrNew(['email' => $email]);
        $isNew = ! $admin->exists;

        $admin->fill([
            'company_id' => $company->id,
            'name' => (string) env('ADMIN_NAME', 'Energy Admin'),
        ]);

        if ($isNew) {
            // Never reset the password of an existing user from the seeder.
            $admin->password = Hash::make($password);
            $admin->email_verified_at = now();
        }

        $admin->save();

        $this->command?->info('Company: '.$company->name.' / Site: '.$site->name);

        if ($isNew) {
            $this->command?->info('Admin: '.$admin->email.' / '.$password);
        } else {
            $this->command?->info('Admin: '.$admin->email.' (already existed; password unchanged)');
        }
    }
}
