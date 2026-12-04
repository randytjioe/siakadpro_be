<?php

return [
    // Kata sandi akun demo. Kosong = DemoSeeder membuat kata sandi acak dan menampilkannya sekali.
    // JANGAN diisi di berkas yang masuk repo; isi hanya lewat .env lokal.
    'password' => env('SEED_DEMO_PASSWORD'),

    // Seeder demo menolak berjalan di produksi kecuali diizinkan eksplisit (rules/04, rules/12).
    'allow_in_production' => (bool) env('SEED_ALLOW_PRODUCTION', false),
];
