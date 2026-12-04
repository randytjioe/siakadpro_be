<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Installment;
use App\Domain\Finance\Models\InstallmentPlan;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\Conflict;
use App\Support\MoneySplit;
use App\Support\RuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Rencana cicilan (rules/07 §5). Σ termin = jumlah tagihan persis; sisa pembulatan masuk termin terakhir. */
final class InstallmentService
{
    public function __construct(private readonly ActivityLogger $audit) {}

    /**
     * Mode otomatis: `terms` + `first_due_date` (+ `interval_days`, bawaan 30).
     * Mode eksplisit: `installments` = [{amount, due_date}, ...] dengan Σ amount = jumlah tagihan.
     *
     * @param  array{terms?: int, first_due_date?: string, interval_days?: int, installments?: list<array{amount: int, due_date: string}>}  $data
     */
    public function create(Invoice $invoice, array $data, User $actor): InstallmentPlan
    {
        return DB::transaction(function () use ($invoice, $data, $actor) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($invoice->status, [InvoiceStatus::BelumBayar, InvoiceStatus::MenungguPembayaran], true) || $invoice->paid_amount > 0) {
                throw new Conflict('Rencana cicilan hanya dapat dibuat untuk tagihan yang belum dibayar sama sekali.');
            }
            if (InstallmentPlan::query()->where('invoice_id', $invoice->id)->exists()) {
                throw new Conflict('Tagihan ini sudah memiliki rencana cicilan.');
            }

            $rows = isset($data['installments']) ? $this->explicit($invoice, $data['installments']) : $this->automatic($invoice, $data);

            $plan = InstallmentPlan::create(['invoice_id' => $invoice->id, 'created_by' => $actor->id]);
            foreach ($rows as $i => $row) {
                Installment::create(['installment_plan_id' => $plan->id, 'seq' => $i + 1, 'amount' => $row['amount'], 'paid_amount' => 0, 'due_date' => $row['due_date']]);
            }

            $this->audit->record('installments.created', $actor, $invoice, ['after' => [
                'invoice_id' => $invoice->id, 'terms' => count($rows), 'amounts' => array_column($rows, 'amount'),
            ]]);

            return $plan->load('installments');
        });
    }

    /** @return list<array{amount: int, due_date: string}> */
    private function automatic(Invoice $invoice, array $data): array
    {
        $terms = (int) ($data['terms'] ?? 0);
        if ($terms < 2 || $terms > 12 || empty($data['first_due_date'])) {
            throw new RuleViolation('Data tidak valid.', ['terms' => ['Isi jumlah termin 2–12 dan tanggal jatuh tempo pertama.']]);
        }
        if ($invoice->amount < $terms) {
            throw new RuleViolation('Data tidak valid.', ['terms' => ['Jumlah termin melebihi jumlah tagihan.']]);
        }
        $first = CarbonImmutable::parse($data['first_due_date']);
        $interval = (int) ($data['interval_days'] ?? 30);

        $rows = [];
        foreach (MoneySplit::equalParts($invoice->amount, $terms) as $i => $amount) {
            $rows[] = ['amount' => $amount, 'due_date' => $first->addDays($i * $interval)->toDateString()];
        }

        return $rows;
    }

    /**
     * @param  list<array{amount: int, due_date: string}>  $items
     * @return list<array{amount: int, due_date: string}>
     */
    private function explicit(Invoice $invoice, array $items): array
    {
        if (count($items) < 2 || count($items) > 12) {
            throw new RuleViolation('Data tidak valid.', ['installments' => ['Jumlah termin harus 2–12.']]);
        }
        $sum = array_sum(array_map(fn ($r) => (int) $r['amount'], $items));
        if ($sum !== $invoice->amount) {
            throw new RuleViolation('Data tidak valid.', ['installments' => ["Jumlah seluruh termin ($sum) harus sama dengan jumlah tagihan ({$invoice->amount})."]]);
        }
        $rows = [];
        $prev = null;
        foreach (array_values($items) as $i => $row) {
            if ((int) $row['amount'] < 1) {
                throw new RuleViolation('Data tidak valid.', ["installments.$i.amount" => ['Jumlah termin harus ≥ 1.']]);
            }
            if ($prev !== null && $row['due_date'] < $prev) {
                throw new RuleViolation('Data tidak valid.', ["installments.$i.due_date" => ['Jatuh tempo termin harus berurutan.']]);
            }
            $prev = $row['due_date'];
            $rows[] = ['amount' => (int) $row['amount'], 'due_date' => (string) $row['due_date']];
        }

        return $rows;
    }
}
