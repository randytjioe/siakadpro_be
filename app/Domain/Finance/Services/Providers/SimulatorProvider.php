<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services\Providers;

use App\Domain\Finance\Models\Invoice;
use App\Domain\People\Models\Student;
use App\Support\RuleViolation;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * Penyedia simulasi untuk demo dan test (rules/07 §3). Mati di produksi (FinanceConfigGuard).
 * Muatan: {"provider_ref": "...", "va_number": "...", "amount": 3800000, "paid_at": "ISO-8601"}.
 * Tanda tangan: header `X-Signature` = HMAC-SHA256 heksadesimal atas badan mentah.
 */
final class SimulatorProvider implements PaymentProvider
{
    public const NAME = 'simulator';

    public function name(): string
    {
        return self::NAME;
    }

    public function createVirtualAccount(Invoice $invoice, Student $student, int $sequence): string
    {
        $digits = preg_replace('/\D/', '', $student->nim) ?? '';

        return (string) config('finance.simulator.va_prefix')
            .str_pad(substr($digits, -12), 12, '0', STR_PAD_LEFT)
            .str_pad((string) ($sequence % 100), 2, '0', STR_PAD_LEFT);
    }

    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret());
    }

    public function verifySignature(string $body, ?string $signature): bool
    {
        if ($signature === null || $signature === '') {
            return false;
        }

        return hash_equals($this->sign($body), strtolower(trim($signature)));
    }

    public function parse(array $payload): ParsedPayment
    {
        $ref = $payload['provider_ref'] ?? null;
        $va = $payload['va_number'] ?? null;
        $amount = $payload['amount'] ?? null;
        $paidAt = $payload['paid_at'] ?? null;

        $errors = [];
        if (! is_string($ref) || $ref === '' || strlen($ref) > 100) {
            $errors['provider_ref'] = ['provider_ref wajib berupa teks 1–100 karakter.'];
        }
        if (! is_string($va) || ! preg_match('/^\d{6,30}$/', $va)) {
            $errors['va_number'] = ['va_number wajib berupa 6–30 digit.'];
        }
        // Uang = integer rupiah murni: tolak float, string desimal, nol, dan negatif.
        if (! is_int($amount) || $amount < 1) {
            $errors['amount'] = ['amount wajib bilangan bulat rupiah ≥ 1.'];
        }
        $at = null;
        if (! is_string($paidAt)) {
            $errors['paid_at'] = ['paid_at wajib berformat ISO-8601.'];
        } else {
            try {
                $at = CarbonImmutable::parse($paidAt);
            } catch (Throwable) {
                $errors['paid_at'] = ['paid_at wajib berformat ISO-8601.'];
            }
        }
        if ($errors !== []) {
            throw new RuleViolation('Muatan webhook tidak valid.', $errors);
        }

        return new ParsedPayment($ref, $va, $amount, $at, ['provider_ref' => $ref, 'amount' => $amount, 'paid_at' => $paidAt]);
    }

    private function secret(): string
    {
        $configured = (string) config('finance.simulator.webhook_secret');
        if ($configured !== '') {
            return $configured;
        }
        // Tanpa konfigurasi: turunkan dari APP_KEY (khusus non-produksi); tidak pernah ditulis ke repo.
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('APP_KEY belum diset; rahasia webhook simulator tidak dapat diturunkan.');
        }

        return hash_hmac('sha256', 'siakadpro:simulator-webhook:v1', $key);
    }
}
