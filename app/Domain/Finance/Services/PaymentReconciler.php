<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Events\PaymentRegistered;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\Clock;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Rekonsiliasi manual oleh keuangan (rules/07 §6): mencocokkan pembayaran `perlu_rekonsiliasi` ke sebuah tagihan,
 * atau menolaknya. Selalu tercatat (siapa, kapan, catatan). Alokasi memakai PaymentApplier yang sama dengan webhook.
 */
final class PaymentReconciler
{
    public function __construct(
        private readonly PaymentApplier $applier,
        private readonly ActivityLogger $audit,
    ) {}

    public function match(Payment $payment, int $invoiceId, ?string $note, User $actor): Payment
    {
        $result = DB::transaction(function () use ($payment, $invoiceId, $note, $actor) {
            $payment = $this->lockPending($payment);
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

            $reason = $this->applier->rejection($invoice, $payment->amount);
            if ($reason !== null) {
                throw new RuleViolation('Pembayaran tidak dapat dicocokkan ke tagihan ini: '.$reason->label().'.', ['invoice_id' => [$reason->label().'.']], 'reconcile_rejected');
            }

            $before = ['status' => $payment->status->value, 'invoice_id' => $payment->invoice_id];
            $this->applier->apply($invoice, $payment->amount);
            $payment->forceFill([
                'invoice_id' => $invoice->id, 'status' => PaymentStatus::Dicocokkan,
                'note' => $note, 'reconciled_by' => $actor->id, 'reconciled_at' => Clock::now(),
            ])->save();

            $this->audit->record('payments.reconciled', $actor, $payment, [
                'before' => $before, 'after' => ['status' => PaymentStatus::Dicocokkan->value, 'invoice_id' => $invoice->id, 'amount' => $payment->amount], 'note' => $note,
            ]);

            return $payment;
        });

        PaymentRegistered::dispatch($result->id);

        return $result;
    }

    public function reject(Payment $payment, string $note, User $actor): Payment
    {
        return DB::transaction(function () use ($payment, $note, $actor) {
            $payment = $this->lockPending($payment);
            $before = ['status' => $payment->status->value];
            $payment->forceFill([
                'status' => PaymentStatus::Ditolak, 'note' => $note, 'reconciled_by' => $actor->id, 'reconciled_at' => Clock::now(),
            ])->save();
            $this->audit->record('payments.reconcile_rejected', $actor, $payment, [
                'before' => $before, 'after' => ['status' => PaymentStatus::Ditolak->value, 'amount' => $payment->amount], 'note' => $note,
            ]);

            return $payment;
        });
    }

    private function lockPending(Payment $payment): Payment
    {
        $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== PaymentStatus::PerluRekonsiliasi) {
            throw new Conflict('Pembayaran ini sudah diputuskan.');
        }

        return $locked;
    }
}
