<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services\Providers;

use App\Domain\Finance\Models\Invoice;
use App\Domain\People\Models\Student;
use App\Support\RuleViolation;

/**
 * Port penyedia pembayaran/VA. Penyedia sungguhan (Q1) diimplementasikan di balik antarmuka ini; Service keuangan
 * tidak mengenal format bank tertentu.
 */
interface PaymentProvider
{
    public function name(): string;

    /** Nomor VA baru untuk tagihan (unik global dijaga DB; pemanggil mengulang bila bentrok). */
    public function createVirtualAccount(Invoice $invoice, Student $student, int $sequence): string;

    /** Tanda tangan badan mentah valid? Wajib waktu-konstan (hash_equals). */
    public function verifySignature(string $body, ?string $signature): bool;

    /**
     * @param  array<string, mixed>  $payload  JSON badan yang sudah di-decode
     *
     * @throws RuleViolation bila bentuk muatan salah
     */
    public function parse(array $payload): ParsedPayment;
}
