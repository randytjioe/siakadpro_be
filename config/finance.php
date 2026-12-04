<?php

/*
 * Keuangan (rules/07, rules/12). Penyedia VA sungguhan BELUM dipilih (Q1, verifikasi): hanya `simulator` yang ada.
 * Di produksi `provider` kosong kecuali diisi eksplisit, dan simulator DILARANG aktif di produksi
 * (pemeriksaan saat boot oleh App\Domain\Finance\Services\FinanceConfigGuard).
 */
return [
    'provider' => env('FINANCE_PROVIDER', env('APP_ENV') === 'production' ? null : 'simulator'),

    'simulator' => [
        // Awalan nomor VA simulator. Contoh, bukan format bank mana pun (Q1).
        'va_prefix' => env('FINANCE_SIMULATOR_VA_PREFIX', '9999'),
        // Kosong = diturunkan dari APP_KEY (khusus non-produksi). TIDAK pernah ditulis di repo/log.
        'webhook_secret' => env('FINANCE_SIMULATOR_WEBHOOK_SECRET'),
    ],

    // Batas ukuran badan webhook (byte).
    'webhook_max_bytes' => (int) env('FINANCE_WEBHOOK_MAX_BYTES', 8192),
];
