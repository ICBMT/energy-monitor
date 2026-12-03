<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreateUserCommand extends Command
{
    protected $signature = 'energy:user:create
                            {email : Login email}
                            {--name= : Display name (defaults to the part before @)}
                            {--password= : Password (prompted when omitted; generated when non-interactive)}
                            {--company= : Company name; omit to create a platform admin}
                            {--unverified : Leave the email address unverified}';

    protected $description = 'Create a panel user: a platform admin, or a user scoped to a company';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That does not look like an email address.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error("A user with {$email} already exists.");

            return self::FAILURE;
        }

        $company = null;
        $companyName = trim((string) ($this->option('company') ?? ''));

        if ($companyName !== '') {
            $company = Company::query()->firstOrCreate(['name' => $companyName]);
        }

        $password = $this->option('password');
        $generated = false;

        if (! is_string($password) || $password === '') {
            $password = $this->option('no-interaction') ? null : $this->secret('Password (leave blank to generate one)');

            if (! is_string($password) || $password === '') {
                $password = Str::password(16);
                $generated = true;
            }
        }

        if (strlen($password) < 8) {
            $this->error('The password must be at least 8 characters.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?? ''));

        $user = User::query()->create([
            'company_id' => $company?->id,
            'name' => $name !== '' ? $name : Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => $this->option('unverified') ? null : now(),
        ]);

        $this->info('User created: '.$user->email);
        $this->line('  Role: '.($company === null ? 'platform admin (all companies)' : 'company user — '.$company->name));

        if ($generated) {
            $this->newLine();
            $this->warn('Generated password: '.$password);
            $this->line('Store it now; it is not shown again.');
        }

        return self::SUCCESS;
    }
}
