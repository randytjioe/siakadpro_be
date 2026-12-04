<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Services\Providers\ProviderRegistry;
use App\Support\AuthFailure;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\Log;

/**
 * Pintu masuk webhook pembayaran (rules/07 §4, rules/12): ukuran -> tanda tangan (waktu-konstan) -> bentuk muatan
 * -> catat idempoten. Gagal tanda tangan = 401 tanpa efek apa pun. Simulator memakai jalur yang SAMA.
 */
final class PaymentWebhookService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentIngestor $ingestor,
    ) {}

    /**
     * @return array{outcome: string, payment_id: int}|null null = penyedia tidak dikenal/tidak aktif (404)
     *
     * @throws AuthFailure tanda tangan salah
     * @throws RuleViolation muatan tidak valid
     */
    public function handle(string $providerName, string $body, ?string $signature): ?array
    {
        $provider = $this->providers->find($providerName);
        if ($provider === null) {
            return null;
        }

        if (! $provider->verifySignature($body, $signature)) {
            // Tanpa badan dan tanpa nomor VA di log (rules/12).
            Log::warning('Webhook pembayaran ditolak: tanda tangan tidak valid.', ['provider' => $providerName]);
            throw new AuthFailure('Tanda tangan tidak valid.');
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            throw new RuleViolation('Muatan webhook tidak valid.');
        }

        $result = $this->ingestor->ingest($providerName, $provider->parse($payload));

        return ['outcome' => $result['outcome'], 'payment_id' => $result['payment']->id];
    }
}
