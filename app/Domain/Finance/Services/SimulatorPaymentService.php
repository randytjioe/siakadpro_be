<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Finance\Services\Providers\ProviderRegistry;
use App\Domain\Finance\Services\Providers\SimulatorProvider;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\Clock;
use App\Support\RuleViolation;
use Illuminate\Support\Str;

/**
 * "Membayar" VA pada mode simulasi (rules/07 §3) agar demo dan test berjalan tanpa penyedia. Membangun muatan
 * webhook bertanda tangan lalu melewatkannya lewat PaymentWebhookService, jadi tidak ada jalan pintas ke "lunas".
 * Mati bila penyedia aktif bukan simulator (otomatis di produksi).
 */
final class SimulatorPaymentService
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly PaymentWebhookService $webhook,
        private readonly ActivityLogger $audit,
    ) {}

    public function enabled(): bool
    {
        return $this->providers->isSimulator();
    }

    /** @return array{outcome: string, payment_id: int} */
    public function pay(Invoice $invoice, ?int $amount, User $actor): array
    {
        /** @var SimulatorProvider $provider */
        $provider = $this->providers->find(SimulatorProvider::NAME) ?? throw new RuleViolation('Simulator pembayaran tidak aktif.');

        $va = VirtualAccount::query()->where('invoice_id', $invoice->id)->where('status', VaStatus::Aktif->value)->first();
        if ($va === null || ! $va->isUsable()) {
            throw new RuleViolation('Buat Virtual Account terlebih dahulu.', ['invoice_id' => ['Tagihan belum memiliki VA aktif.']]);
        }

        $body = json_encode([
            'provider_ref' => 'SIM-'.strtoupper(Str::ulid()->toBase32()),
            'va_number' => $va->number,
            'amount' => $amount ?? $invoice->remaining(),
            'paid_at' => Clock::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $this->audit->record('payments.simulated', $actor, $invoice, ['after' => ['invoice_id' => $invoice->id]]);

        return $this->webhook->handle(SimulatorProvider::NAME, $body, $provider->sign($body))
            ?? throw new RuleViolation('Simulator pembayaran tidak aktif.');
    }
}
