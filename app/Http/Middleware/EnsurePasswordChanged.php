<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Akun dengan kata sandi sementara hanya boleh mengganti kata sandi (rules/05). */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message' => 'Anda harus mengganti kata sandi sebelum melanjutkan.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}
