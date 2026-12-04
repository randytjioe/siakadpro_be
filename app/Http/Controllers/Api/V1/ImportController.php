<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\People\Enums\ImportRowStatus;
use App\Domain\People\Enums\ImportType;
use App\Domain\People\Http\Requests\ImportPreviewRequest;
use App\Domain\People\Http\Resources\ImportBatchResource;
use App\Domain\People\Http\Resources\ImportRowResource;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Services\Import\ImportService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ImportService $imports) {}

    /** Templat CSV resmi (header + satu contoh baris). */
    public function template(string $type): StreamedResponse
    {
        Gate::authorize('create', ImportBatch::class);
        $enum = ImportType::tryFrom($type) ?? abort(404);

        $rows = match ($enum) {
            ImportType::Students => [['nim', 'nama', 'prodi', 'angkatan', 'nik', 'nama_ibu', 'tgl_lahir', 'hp', 'dosen_wali'],
                ['2311100001', 'Contoh Mahasiswa', 'TI', '2023', '', '', '2004-05-17', '081234567890', '']],
            ImportType::Lecturers => [['nidn', 'nip', 'nama', 'prodi', 'hp'],
                ['0012345678', '', 'Contoh Dosen, M.Kom.', 'TI', '081234567890']],
        };

        return $this->csv("templat-{$enum->value}.csv", $rows);
    }

    /** Langkah 1: pratinjau. TIDAK menulis ke tabel domain. */
    public function preview(ImportPreviewRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $batch = $this->imports->preview(
            $request->user(),
            ImportType::from($request->string('type')->toString()),
            (string) file_get_contents($file->getRealPath()),
            $file->getClientOriginalName(),
        );

        return $this->created(new ImportBatchResource($batch, $this->imports->counts($batch)));
    }

    public function show(ImportBatch $batch): JsonResponse
    {
        Gate::authorize('view', $batch);

        return $this->ok(new ImportBatchResource($batch, $this->imports->counts($batch)));
    }

    public function rows(Request $request, ImportBatch $batch): JsonResponse
    {
        Gate::authorize('view', $batch);

        $status = ImportRowStatus::tryFrom($request->string('status')->toString());
        $page = $batch->rows()->when($status, fn ($q, $s) => $q->where('status', $s->value))
            ->orderBy('row_no')->paginate($this->perPage($request->integer('per_page') ?: null, 50));

        return $this->paginated($page, ImportRowResource::class);
    }

    /** Laporan galat: baris tidak valid dan duplikat beserta alasannya. */
    public function errors(ImportBatch $batch): StreamedResponse
    {
        Gate::authorize('view', $batch);

        $rows = [['baris', 'kunci', 'status', 'alasan']];
        foreach ($batch->rows()->whereIn('status', [ImportRowStatus::Invalid->value, ImportRowStatus::Duplikat->value])->orderBy('row_no')->cursor() as $row) {
            $rows[] = [$row->row_no, $row->key ?? '', $row->status->label(), implode('; ', $row->errors ?? [])];
        }

        return $this->csv("galat-impor-{$batch->ulid}.csv", $rows);
    }

    /** Langkah 2: terapkan. Dikunci atomik; 409 bila sudah diterapkan/berjalan. */
    public function apply(Request $request, ImportBatch $batch): JsonResponse
    {
        Gate::authorize('apply', $batch);
        $batch = $this->imports->apply($batch, $request->user());

        return $this->ok(new ImportBatchResource($batch, $this->imports->counts($batch)), [], 202);
    }

    /** @param  list<list<string|int>>  $rows */
    private function csv(string $filename, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                // Cegah injeksi rumus spreadsheet pada sel yang diawali = + - @
                fputcsv($out, array_map(fn ($c) => is_string($c) && preg_match('/^[=+\-@]/', $c) === 1 ? "'".$c : $c, $row), ',', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
