<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Models\Invoice;
use App\Support\Clock;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laporan keuangan (rules/07 §6, rules/17). Agregat dihitung di SQL dari `payments`/`invoices`, bukan dari kolom
 * turunan yang bisa basi. Tunggakan per prodi = Σ(amount − paid_amount) tagihan terbuka yang jatuh tempo; angka itu
 * SAMA dengan Σ daftar detail karena keduanya memakai query dasar yang sama (`arrearsQuery`).
 */
final class FinanceReportService
{
    /**
     * Penerimaan per hari kampus (`paid_on`) dan per penyedia. Hanya pembayaran yang sudah dialokasikan.
     * Pembayaran `perlu_rekonsiliasi` dilaporkan terpisah (belum dihitung sebagai penerimaan).
     *
     * @return array{from: string, to: string, days: list<array<string, mixed>>, total_rupiah: int, pending_reconciliation: array{count: int, total_rupiah: int}}
     */
    public function dailyPayments(CarbonInterface $from, CarbonInterface $to): array
    {
        $applied = [PaymentStatus::Diterima->value, PaymentStatus::Dicocokkan->value];

        $rows = DB::table('payments')
            ->selectRaw('paid_on, provider, COUNT(*) AS payments, SUM(amount) AS total')
            ->whereIn('status', $applied)
            ->whereDate('paid_on', '>=', $from->toDateString())->whereDate('paid_on', '<=', $to->toDateString())
            ->groupBy('paid_on', 'provider')->orderBy('paid_on')->orderBy('provider')
            ->get();

        $days = [];
        foreach ($rows as $row) {
            $date = substr((string) $row->paid_on, 0, 10);
            $days[$date] ??= ['date' => $date, 'count' => 0, 'total_rupiah' => 0, 'by_provider' => []];
            $days[$date]['count'] += (int) $row->payments;
            $days[$date]['total_rupiah'] += (int) $row->total;
            $days[$date]['by_provider'][] = ['provider' => $row->provider, 'count' => (int) $row->payments, 'total_rupiah' => (int) $row->total];
        }

        $pending = DB::table('payments')
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')
            ->where('status', PaymentStatus::PerluRekonsiliasi->value)
            ->whereDate('paid_on', '>=', $from->toDateString())->whereDate('paid_on', '<=', $to->toDateString())
            ->first();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => array_values($days),
            'total_rupiah' => (int) array_sum(array_column($days, 'total_rupiah')),
            'pending_reconciliation' => ['count' => (int) $pending->n, 'total_rupiah' => (int) $pending->total],
        ];
    }

    /**
     * Tunggakan per prodi pada tanggal kampus $asOf (bawaan hari ini).
     *
     * @param  list<int>|null  $programIds  null = semua prodi (kaprodi dibatasi ke prodinya)
     * @return array{as_of: string, programs: list<array<string, mixed>>, total_rupiah: int, invoices: int}
     */
    public function arrears(?array $programIds = null, ?CarbonInterface $asOf = null): array
    {
        $asOf ??= Clock::campusToday();

        $rows = $this->arrearsQuery($programIds, $asOf)
            ->join('study_programs', 'study_programs.id', '=', 'students.study_program_id')
            ->selectRaw('students.study_program_id AS program_id, study_programs.code AS program_code, study_programs.name AS program_name, '
                .'COUNT(invoices.id) AS invoices, COUNT(DISTINCT invoices.student_id) AS students, SUM(invoices.amount - invoices.paid_amount) AS outstanding')
            ->groupBy('students.study_program_id', 'study_programs.code', 'study_programs.name')
            ->orderBy('study_programs.code')
            ->get();

        $programs = $rows->map(fn ($r) => [
            'study_program_id' => (int) $r->program_id, 'code' => $r->program_code, 'name' => $r->program_name,
            'invoices' => (int) $r->invoices, 'students' => (int) $r->students, 'outstanding_rupiah' => (int) $r->outstanding,
        ])->values()->all();

        return [
            'as_of' => $asOf->toDateString(),
            'programs' => $programs,
            'total_rupiah' => (int) array_sum(array_column($programs, 'outstanding_rupiah')),
            'invoices' => (int) array_sum(array_column($programs, 'invoices')),
        ];
    }

    /** Query daftar tunggakan (detail) dengan filter yang SAMA persis dengan `arrears()`. */
    public function arrearsDetailQuery(?array $programIds, ?int $studyProgramId, ?CarbonInterface $asOf = null): Builder
    {
        $asOf ??= Clock::campusToday();
        $ids = $studyProgramId !== null
            ? ($programIds === null ? [$studyProgramId] : array_values(array_intersect($programIds, [$studyProgramId])))
            : $programIds;

        return Invoice::query()
            ->whereIn('invoices.status', $this->openStatuses())
            ->whereDate('invoices.due_date', '<', $asOf->toDateString())
            ->whereRaw('invoices.amount > invoices.paid_amount')
            ->whereHas('student', fn (Builder $s) => $s->when($ids !== null, fn ($w) => $w->whereIn('students.study_program_id', $ids)));
    }

    private function arrearsQuery(?array $programIds, CarbonInterface $asOf): \Illuminate\Database\Query\Builder
    {
        return DB::table('invoices')
            ->join('students', 'students.id', '=', 'invoices.student_id')
            ->whereIn('invoices.status', $this->openStatuses())
            ->whereDate('invoices.due_date', '<', $asOf->toDateString())
            ->whereRaw('invoices.amount > invoices.paid_amount')
            ->when($programIds !== null, fn ($q) => $q->whereIn('students.study_program_id', $programIds));
    }

    /** @return list<string> */
    private function openStatuses(): array
    {
        return array_values(array_map(fn (InvoiceStatus $s) => $s->value, array_filter(InvoiceStatus::cases(), fn (InvoiceStatus $s) => $s->isOpen())));
    }
}
