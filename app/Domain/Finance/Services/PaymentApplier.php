<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\ReconcileReason;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\InstallmentPlan;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\VirtualAccount;

/**
 * Satu-satunya tempat uang dialokasikan ke tagihan. Dipanggil di DALAM transaksi dengan baris tagihan terkunci
 * (webhook dan rekonsiliasi manual memakai logika yang sama).
 */
final class PaymentApplier
{
    public function __construct(private readonly InvoiceStateMachine $machine) {}

    /**
     * Mengapa $amount TIDAK boleh dialokasikan ke $invoice (null = boleh). Tidak menebak: lebih/kurang = rekonsiliasi.
     */
    public function rejection(Invoice $invoice, int $amount): ?ReconcileReason
    {
        if ($invoice->status === InvoiceStatus::Dibatalkan) {
            return ReconcileReason::TagihanDibatalkan;
        }
        $remaining = $invoice->remaining();
        if ($invoice->status === InvoiceStatus::Lunas || $remaining === 0) {
            return ReconcileReason::TagihanSudahLunas;
        }
        if ($amount > $remaining) {
            return ReconcileReason::JumlahLebih;
        }
        // Tanpa rencana cicilan jumlah harus pas; dengan cicilan boleh sebagian (dialokasikan ke termin tertua).
        if ($amount < $remaining && ! InstallmentPlan::query()->where('invoice_id', $invoice->id)->exists()) {
            return ReconcileReason::JumlahKurang;
        }

        return null;
    }

    /** Alokasikan $amount (sudah lolos `rejection`). Memperbarui paid_amount, termin, status tagihan, status VA. */
    public function apply(Invoice $invoice, int $amount): void
    {
        $plan = InstallmentPlan::query()->with('installments')->where('invoice_id', $invoice->id)->first();
        if ($plan !== null) {
            $left = $amount;
            foreach ($plan->installments as $installment) {
                if ($left === 0) {
                    break;
                }
                $take = min($installment->remaining(), $left);
                if ($take > 0) {
                    $installment->paid_amount += $take;
                    $installment->save();
                    $left -= $take;
                }
            }
        }

        $invoice->paid_amount += $amount;
        $this->machine->apply($invoice, $invoice->paid_amount >= $invoice->amount ? InvoiceStatus::Lunas : InvoiceStatus::Cicilan);
        $invoice->save();

        if ($invoice->status === InvoiceStatus::Lunas) {
            VirtualAccount::query()->where('invoice_id', $invoice->id)->where('status', VaStatus::Aktif->value)
                ->update(['status' => VaStatus::Dibayar->value, 'active_invoice_id' => null]);
        }
    }
}
