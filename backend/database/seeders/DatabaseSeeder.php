<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Production never gets fake people: `php artisan db:seed` is a no-op there. */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Skipping demo data in production.');

            return;
        }

        $this->call(DemoSeeder::class);
    }
}
