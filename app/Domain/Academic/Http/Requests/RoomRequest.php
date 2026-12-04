<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Models\Room;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Room::class);
    }

    public function rules(): array
    {
        $update = $this->route('room') instanceof Room;
        $req = $update ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:20', Rule::unique('rooms', 'code')->ignore($this->route('room'))],
            'name' => [$req, 'string', 'max:150'],
            'capacity' => [$req, 'integer', 'between:1,2000'],
            'kind' => ['sometimes', 'string', 'in:kelas,lab,aula'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode', 'name' => 'nama', 'capacity' => 'kapasitas', 'kind' => 'jenis ruang', 'is_active' => 'status aktif'];
    }
}
