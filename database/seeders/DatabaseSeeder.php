<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Only the essentials. The demo meter with sample readings is opt-in:
        //   php artisan db:seed --class=DemoEnergySeeder
        $this->call([
            BootstrapSeeder::class,
        ]);
    }
}
