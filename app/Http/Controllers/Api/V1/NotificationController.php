<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Http\Resources\NotificationResource;
use App\Domain\Identity\Models\Notification;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Notifikasi milik pengguna sendiri. Lingkup di query (bukan hanya Policy): milik orang lain = 404. */
class NotificationController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $page = Notification::query()->where('user_id', $user->id)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return response()->json([
            'data' => NotificationResource::collection(collect($page->items()))->resolve(),
            'meta' => [
                'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'unread' => Notification::query()->where('user_id', $user->id)->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function markRead(Request $request, int $notification): JsonResponse
    {
        $row = Notification::query()->where('user_id', $request->user()->id)->findOrFail($notification);
        if ($row->read_at === null) {
            $row->forceFill(['read_at' => Clock::now()])->save();
        }

        return $this->ok(new NotificationResource($row));
    }
}
