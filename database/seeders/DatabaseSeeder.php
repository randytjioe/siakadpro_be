<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Data demo TIDAK dijalankan di produksi. Di produksi buat Super Admin pertama dengan
     * `php artisan siakad:make-admin`; seeder demo hanya lewat `--class=DemoSeeder` dan SEED_ALLOW_PRODUCTION.
     */
    public function run(): void
    {
        if (! app()->isProduction()) {
            $this->call(DemoSeeder::class);
        }
    }
}
