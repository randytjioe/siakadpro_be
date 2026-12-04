<?php

declare(strict_types=1);

namespace App\Domain\Classes\Http\Resources;

use App\Domain\Classes\Models\ClassMeeting;
use App\Domain\Classes\Models\CourseClass;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CourseClass */
class ClassResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'academic_period_id' => $this->academic_period_id,
            'period' => $this->whenLoaded('period', fn () => ['id' => $this->period->id, 'code' => $this->period->code, 'name' => $this->period->name]),
            'course_id' => $this->course_id,
            'course' => $this->whenLoaded('course', fn () => [
                'id' => $this->course->id, 'code' => $this->course->code, 'name' => $this->course->name,
                'credits' => $this->course->credits, 'semester' => $this->course->semester,
            ]),
            'study_program_id' => $this->study_program_id,
            'section' => $this->section,
            'capacity' => $this->capacity,
            'enrolled_count' => $this->enrolled_count,
            'available' => max(0, $this->capacity - $this->enrolled_count),
            'is_active' => $this->is_active,
            'lecturers' => $this->whenLoaded('lecturers', fn () => $this->lecturers->map(fn ($l) => [
                'id' => $l->id, 'name' => $l->name, 'is_coordinator' => (bool) $l->pivot->is_coordinator,
            ])->values()->all()),
            'meetings' => $this->whenLoaded('meetings', fn () => $this->meetings->map(fn (ClassMeeting $m) => [
                'id' => $m->id,
                'day' => $m->day,
                'day_label' => $m->weekday()->label(),
                'starts_at' => $m->starts_at,
                'ends_at' => $m->ends_at,
                'room_id' => $m->room_id,
                'room' => $m->relationLoaded('room') ? ['id' => $m->room->id, 'code' => $m->room->code, 'name' => $m->room->name] : null,
            ])->values()->all()),
        ];
    }
}
