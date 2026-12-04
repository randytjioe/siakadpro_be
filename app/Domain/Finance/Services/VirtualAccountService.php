<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Finance\Services\Providers\ProviderRegistry;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\Clock;
use App\Support\Conflict;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Virtual Account (rules/07 §3): satu VA aktif per tagihan (dijaga UNIQUE `active_invoice_id`); permintaan berulang
 * mengembalikan VA yang sama; VA kedaluwarsa diganti VA baru.
 */
final class VirtualAccountService
{
    private const NUMBER_RETRIES = 5;

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly InvoiceStateMachine $machine,
        private readonly AcademicRules $rules,
        private readonly ActivityLogger $audit,
    ) {}

    /** @return array{0: VirtualAccount, 1: bool} [VA, baru dibuat?] */
    public function issue(Invoice $invoice, User $actor): array
    {
        $provider = $this->providers->active();

        return DB::transaction(function () use ($invoice, $actor, $provider) {
            $invoice = Invoice::query()->with('student')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! $invoice->status->isOpen()) {
                throw new Conflict("Tagihan berstatus \"{$invoice->status->label()}\" tidak dapat dibayar.");
            }

            $existing = VirtualAccount::query()->where('invoice_id', $invoice->id)->where('status', VaStatus::Aktif->value)->first();
            if ($existing !== null) {
                if ($existing->expires_at->isFuture()) {
                    return [$existing, false];
                }
                $existing->update(['status' => VaStatus::Kedaluwarsa, 'active_invoice_id' => null]);
            }

            $sequence = VirtualAccount::query()->whereHas('invoice', fn ($q) => $q->where('student_id', $invoice->student_id))->count() + 1;
            $expiresAt = Clock::now()->addHours($this->rules->int('va_expiry_hours'));

            for ($attempt = 0; $attempt < self::NUMBER_RETRIES; $attempt++) {
                try {
                    $va = VirtualAccount::create([
                        'invoice_id' => $invoice->id,
                        'number' => $provider->createVirtualAccount($invoice, $invoice->student, $sequence + $attempt),
                        'provider' => $provider->name(),
                        'status' => VaStatus::Aktif,
                        'active_invoice_id' => $invoice->id,
                        'expires_at' => $expiresAt,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Nomor bentrok -> coba urutan berikutnya. (Konflik "VA aktif" tidak mungkin: baris tagihan terkunci.)
                    continue;
                }

                if ($invoice->status === InvoiceStatus::BelumBayar) {
                    $this->machine->apply($invoice, InvoiceStatus::MenungguPembayaran);
                    $invoice->save();
                }
                // Nomor VA penuh tidak masuk audit (rules/12); cukup empat digit terakhir.
                $this->audit->record('va.created', $actor, $invoice, ['after' => ['va_last4' => substr($va->number, -4), 'provider' => $va->provider]]);

                return [$va, true];
            }

            throw new Conflict('Nomor VA gagal dibuat. Coba lagi beberapa saat lagi.');
        });
    }

    /**
     * Tandai VA kedaluwarsa (dijalankan scheduler). Tagihan yang hanya menunggu VA itu kembali ke "belum bayar";
     * tagihan cicilan tetap cicilan. Pembayaran yang tetap masuk nanti dicatat dan masuk rekonsiliasi.
     *
     * @return int jumlah VA yang ditandai
     */
    public function expireDue(): int
    {
        $due = VirtualAccount::query()->where('status', VaStatus::Aktif->value)->where('expires_at', '<=', Clock::now())
            ->get(['id', 'invoice_id']);
        if ($due->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($due) {
            VirtualAccount::query()->whereIn('id', $due->pluck('id'))->update(['status' => VaStatus::Kedaluwarsa->value, 'active_invoice_id' => null]);
            // menunggu_pembayaran -> belum_bayar adalah transisi sah InvoiceStateMachine.
            Invoice::query()->whereIn('id', $due->pluck('invoice_id'))->where('status', InvoiceStatus::MenungguPembayaran->value)
                ->where('paid_amount', 0)->update(['status' => InvoiceStatus::BelumBayar->value]);
        });

        return $due->count();
    }
}
