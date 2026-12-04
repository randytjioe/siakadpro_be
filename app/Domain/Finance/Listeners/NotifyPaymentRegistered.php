<?php

declare(strict_types=1);

namespace App\Domain\Finance\Listeners;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Events\PaymentRegistered;
use App\Domain\Finance\Models\Payment;
use App\Domain\Identity\Services\NotificationService;
use App\Domain\People\Models\Student;

/** Memberi tahu mahasiswa. Tidak memuat keputusan bisnis; isi tanpa nomor VA. */
final class NotifyPaymentRegistered
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function handle(PaymentRegistered $event): void
    {
        $payment = Payment::query()->with('invoice')->find($event->paymentId);
        if ($payment === null || $payment->invoice === null) {
            return;
        }
        $userId = Student::query()->whereKey($payment->invoice->student_id)->value('user_id');
        if ($userId === null) {
            return;
        }

        $paid = $payment->invoice->status === InvoiceStatus::Lunas;
        $this->notifications->notify(
            (int) $userId,
            $paid ? 'payment.paid' : 'payment.partial',
            $paid ? 'Pembayaran diterima' : 'Pembayaran cicilan diterima',
            $paid ? "{$payment->invoice->description} lunas." : "Pembayaran cicilan untuk {$payment->invoice->description} diterima.",
            ['invoice_id' => $payment->invoice_id],
        );
    }
}
