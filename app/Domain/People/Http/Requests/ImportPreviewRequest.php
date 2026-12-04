<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Requests;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\People\Enums\ImportType;
use App\Domain\People\Models\ImportBatch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', ImportBatch::class);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(ImportType::class)],
            // Ukuran dari pengaturan (KB). Tipe diperiksa lewat ekstensi dan isi (UTF-8) di CsvReader.
            'file' => ['required', 'file', 'extensions:csv,txt', 'max:'.app(AcademicRules::class)->int('import_max_kb')],
        ];
    }

    public function attributes(): array
    {
        return ['type' => 'jenis impor', 'file' => 'berkas'];
    }
}
