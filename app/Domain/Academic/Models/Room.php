<?php

declare(strict_types=1);

namespace App\Domain\Academic\Models;

use Database\Factories\RoomFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[UseFactory(RoomFactory::class)]
class Room extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['code', 'name', 'capacity', 'kind', 'is_active'];

    protected function casts(): array
    {
        return ['capacity' => 'integer', 'is_active' => 'boolean'];
    }
}
