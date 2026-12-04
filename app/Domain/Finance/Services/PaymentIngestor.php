<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Enums\ReconcileReason;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Events\PaymentRegistered;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Finance\Services\Providers\ParsedPayment;
use App\Domain\Identity\Services\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Mencatat pembayaran dari penyedia (rules/07 §4). IDEMPOTEN per (provider, provider_ref); tidak pernah menebak:
 * VA tak dikenal, VA kedaluwarsa, tagihan batal/lunas, atau jumlah tidak sesuai = disimpan `perlu_rekonsiliasi`
 * dan TIDAK dialokasikan. Audit ditulis di transaksi yang sama (gagal log = gagal pembayaran, rules/18).
 */
final class PaymentIngestor
{
    public const ACCEPTED = 'accepted';

    public const DUPLICATE = 'duplicate';

    public const NEEDS_RECONCILIATION = 'perlu_rekonsiliasi';

    public function __construct(
        private readonly PaymentApplier $applier,
        private readonly ActivityLogger $audit,
    ) {}

    /** @return array{outcome: string, payment: Payment} */
    public function ingest(string $provider, ParsedPayment $parsed): array
    {
        $result = DB::transaction(fn () => $this->record($provider, $parsed));

        if ($result['outcome'] === self::ACCEPTED) {
            // Setelah commit: buka syarat KRS (Sesi 3) dan beri tahu mahasiswa.
            PaymentRegistered::dispatch($result['payment']->id);
        }

        return $result;
    }

    /** @return array{outcome: string, payment: Payment} */
    private function record(string $provider, ParsedPayment $p): array
    {
        $existing = Payment::query()->where('provider', $provider)->where('provider_ref', $p->providerRef)->first();
        if ($existing !== null) {
            return ['outcome' => self::DUPLICATE, 'payment' => $existing];
        }

        $va = VirtualAccount::query()->where('number', $p->vaNumber)->first();
        // Kunci baris tagihan: dua pembayaran ke tagihan yang sama berjalan berurutan.
        $invoice = $va === null ? null : Invoice::query()->whereKey($va->invoice_id)->lockForUpdate()->first();

        $reason = null;
        if ($va === null || $invoice === null) {
            $reason = ReconcileReason::VaTidakDikenal;
        } elseif ($va->status === VaStatus::Kedaluwarsa || ($va->status === VaStatus::Aktif && ! $va->expires_at->isFuture())) {
            $reason = ReconcileReason::VaKedaluwarsa;
        } else {
            $reason = $this->applier->rejection($invoice, $p->amount);
        }

        try {
            $payment = Payment::create([
                'invoice_id' => $invoice?->id,
                'provider' => $provider,
                'provider_ref' => $p->providerRef,
                'va_number' => $p->vaNumber,
                'amount' => $p->amount,
                'paid_at' => $p->paidAt,
                'paid_on' => $p->paidAt->setTimezone((string) config('campus.timezone'))->toDateString(),
                'status' => $reason === null ? PaymentStatus::Diterima : PaymentStatus::PerluRekonsiliasi,
                'reconcile_reason' => $reason,
                'raw' => $p->raw,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Penyedia mengirim ref yang sama bersamaan; pemenang sudah tercatat.
            return ['outcome' => self::DUPLICATE, 'payment' => Payment::query()->where('provider', $provider)->where('provider_ref', $p->providerRef)->firstOrFail()];
        }

        if ($reason === null) {
            $this->applier->apply($invoice, $p->amount);
        }

        // Nomor VA tidak masuk properti audit (rules/12).
        $this->audit->record('payments.received', null, $payment, ['after' => [
            'payment_id' => $payment->id, 'invoice_id' => $invoice?->id, 'amount' => $payment->amount,
            'status' => $payment->status->value, 'reason' => $reason?->value, 'provider' => $provider,
        ]]);

        return ['outcome' => $reason === null ? self::ACCEPTED : self::NEEDS_RECONCILIATION, 'payment' => $payment];
    }
}
