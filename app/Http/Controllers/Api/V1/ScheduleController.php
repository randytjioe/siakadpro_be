<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Classes\Services\ScheduleService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduleController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ScheduleService $schedule) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'range' => ['sometimes', 'in:day,week'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return $this->ok($this->schedule->forUser(
            $request->user(),
            $data['range'] ?? 'week',
            isset($data['date']) ? CarbonImmutable::parse($data['date']) : null,
        ));
    }
}
