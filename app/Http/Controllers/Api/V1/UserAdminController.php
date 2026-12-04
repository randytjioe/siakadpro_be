<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Http\Requests\StoreUserRequest;
use App\Domain\Identity\Http\Requests\UpdateUserRolesRequest;
use App\Domain\Identity\Http\Requests\UpdateUserScopesRequest;
use App\Domain\Identity\Http\Resources\UserResource;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\PasswordService;
use App\Domain\Identity\Services\UserAdminService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Pengguna & peran (hanya Super Admin). */
class UserAdminController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly UserAdminService $users,
        private readonly PasswordService $passwords,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('manage', User::class);

        $page = User::query()->with('roleAssignments')
            ->when($request->string('role')->toString(), fn ($q, $role) => $q->whereIn('id', RoleAssignment::query()->where('role', $role)->select('user_id')))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->string('q')->trim()->toString(), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('username', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderBy('username')->paginate($this->perPage($request->integer('per_page') ?: null))->withQueryString();

        return $this->paginated($page, UserResource::class);
    }

    public function show(User $user): JsonResponse
    {
        Gate::authorize('manage', User::class);

        return $this->ok(new UserResource($user));
    }

    /** Membuat akun staf. Kata sandi sementara ditampilkan SEKALI di respons ini. */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $result = $this->users->create($request->validated(), $request->validated('roles'), $request->user());

        return $this->created([
            'user' => (new UserResource($result['user']))->resolve(),
            'temporary_password' => $result['temporary_password'],
        ]);
    }

    public function updateRoles(UpdateUserRolesRequest $request, User $user): JsonResponse
    {
        return $this->ok(new UserResource($this->users->setRoles($user, $request->validated('roles'), $request->user())));
    }

    public function updateScopes(UpdateUserScopesRequest $request, User $user): JsonResponse
    {
        return $this->ok(new UserResource($this->users->setProgramScopes($user, $request->validated('study_program_ids'), $request->user())));
    }

    public function activate(Request $request, User $user): JsonResponse
    {
        Gate::authorize('manage', User::class);

        return $this->ok(new UserResource($this->users->setActive($user, true, $request->user())));
    }

    public function deactivate(Request $request, User $user): JsonResponse
    {
        Gate::authorize('manage', User::class);

        return $this->ok(new UserResource($this->users->setActive($user, false, $request->user())));
    }

    /** Reset: kata sandi sementara ditampilkan SEKALI; akun wajib menggantinya; semua token dicabut. */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        Gate::authorize('manage', User::class);

        return $this->ok(['temporary_password' => $this->passwords->reset($user, $request->user())]);
    }
}
