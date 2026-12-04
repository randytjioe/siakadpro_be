<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Http\Resources\ActivityLogResource;
use App\Domain\Identity\Models\ActivityLog;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Audit log: hanya baca, hanya Super Admin (rules/18). */
class ActivityLogController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ActivityLog::class);

        $page = ActivityLog::query()->with('user:id,name,username')
            ->when($request->string('action')->trim()->toString(), function ($q, $action) {
                // awalan kategori ("auth") atau aksi lengkap ("auth.login")
                $q->where('action', 'like', addcslashes($action, '%_\\').'%');
            })
            ->when($request->integer('user_id'), fn ($q, $id) => $q->where('user_id', $id))
            ->when($request->string('subject_type')->toString(), fn ($q, $t) => $q->where('subject_type', $t))
            ->when($request->string('from')->toString(), fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($request->string('to')->toString(), fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'))
            ->orderByDesc('id')
            ->paginate($this->perPage($request->integer('per_page') ?: null, 50))->withQueryString();

        return $this->paginated($page, ActivityLogResource::class);
    }
}
