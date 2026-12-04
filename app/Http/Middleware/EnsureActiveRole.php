<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setiap permintaan terautentikasi WAJIB membawa peran aktif yang masih dimiliki akun dan akun yang aktif.
 * Tanpa itu semua Policy gagal-tertutup, jadi ditolak lebih awal dengan pesan yang jelas.
 * Dengan parameter (`role:baak,super_admin`) sekaligus membatasi ke peran aktif tertentu (pemeriksaan kasar).
 */
class EnsureActiveRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || ! $user->is_active) {
            return response()->json(['message' => 'Sesi tidak valid. Silakan masuk kembali.'], 401);
        }

        $active = $user->activeRole();
        if ($active === null) {
            return response()->json(['message' => 'Peran aktif tidak valid. Silakan masuk kembali.'], 403);
        }

        if ($roles !== [] && ! in_array($active->value, $roles, true)) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke sumber daya ini.'], 403);
        }

        return $next($request);
    }
}
