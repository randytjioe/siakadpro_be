<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services\Providers;

use App\Support\Unavailable;

/**
 * Daftar penyedia yang BOLEH dipakai pada konfigurasi saat ini. Penyedia nyata ditambahkan di sini saat Q1 diputuskan.
 * `active()` = penyedia pembuat VA; `find()` = penyedia yang boleh memanggil webhook (hanya yang aktif).
 */
final class ProviderRegistry
{
    /** @param  array<string, PaymentProvider>  $providers */
    public function __construct(private readonly array $providers) {}

    public function find(string $name): ?PaymentProvider
    {
        $configured = config('finance.provider');
        if ($configured === null || $configured === '' || $configured !== $name) {
            return null;
        }

        return $this->providers[$name] ?? null;
    }

    public function active(): PaymentProvider
    {
        $configured = (string) config('finance.provider');
        $provider = $configured === '' ? null : $this->find($configured);
        if ($provider === null) {
            throw new Unavailable('Penyedia pembayaran belum dikonfigurasi. Hubungi keuangan kampus.');
        }

        return $provider;
    }

    public function isSimulator(): bool
    {
        return config('finance.provider') === SimulatorProvider::NAME;
    }
}
