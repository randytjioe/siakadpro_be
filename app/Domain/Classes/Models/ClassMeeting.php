<?php

declare(strict_types=1);

namespace App\Domain\Classes\Models;

use App\Domain\Academic\Models\Room;
use App\Domain\Classes\Enums\Weekday;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassMeeting extends Model
{
    protected $fillable = ['class_id', 'day', 'starts_at', 'ends_at', 'room_id'];

    protected function casts(): array
    {
        return ['day' => 'integer'];
    }

    public function courseClass(): BelongsTo
    {
        return $this->belongsTo(CourseClass::class, 'class_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function weekday(): Weekday
    {
        return Weekday::from($this->day);
    }
}
