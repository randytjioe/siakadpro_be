<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Http\Requests\UpdateSettingsRequest;
use App\Domain\Academic\Models\Setting;
use App\Domain\Academic\Services\SettingsService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Aturan akademik yang dapat diatur (hanya Super Admin). */
class SettingController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly SettingsService $settings) {}

    public function show(): JsonResponse
    {
        Gate::authorize('manage', Setting::class);

        return $this->ok($this->settings->current());
    }

    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        return $this->ok($this->settings->update($request->validated('settings'), $request->user()));
    }
}
