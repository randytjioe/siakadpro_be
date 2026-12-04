<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Http\Requests\ChangePasswordRequest;
use App\Domain\Identity\Http\Requests\LoginRequest;
use App\Domain\Identity\Http\Requests\SwitchRoleRequest;
use App\Domain\Identity\Http\Resources\UserResource;
use App\Domain\Identity\Services\Authenticator;
use App\Domain\Identity\Services\PasswordService;
use App\Domain\Identity\Services\RoleSwitcher;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    use ApiResponse;

    public function login(LoginRequest $request, Authenticator $auth): JsonResponse
    {
        $result = $auth->attempt($request->string('username')->toString(), $request->string('password')->toString());
        $user = $result['user']->loadMissing(['student:id,user_id', 'lecturer:id,user_id']);

        return $this->ok([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'user' => (new UserResource($user))->resolve(),
        ]);
    }

    public function logout(Request $request, Authenticator $auth): JsonResponse
    {
        $auth->logout($request->user());

        return $this->ok(['message' => 'Anda telah keluar.']);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->loadMissing(['student:id,user_id', 'lecturer:id,user_id'])));
    }

    public function switchRole(SwitchRoleRequest $request, RoleSwitcher $switcher): JsonResponse
    {
        $switcher->switch($request->user(), $request->string('role')->toString());

        return $this->ok(new UserResource($request->user()->loadMissing(['student:id,user_id', 'lecturer:id,user_id'])));
    }

    public function changePassword(ChangePasswordRequest $request, PasswordService $passwords): JsonResponse
    {
        $passwords->change($request->user(), $request->string('current_password')->toString(), $request->string('password')->toString());

        return $this->ok(['message' => 'Kata sandi berhasil diganti.']);
    }
}
