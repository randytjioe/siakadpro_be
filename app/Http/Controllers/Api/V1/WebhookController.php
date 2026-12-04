<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Services\PaymentWebhookService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Webhook pembayaran: di luar auth:sanctum, diamankan tanda tangan HMAC (rules/07 §4, rules/12). */
class WebhookController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PaymentWebhookService $webhook) {}

    public function payment(Request $request, string $provider): JsonResponse
    {
        $body = $request->getContent();
        if (strlen($body) > (int) config('finance.webhook_max_bytes')) {
            return $this->fail('Badan permintaan terlalu besar.', 413);
        }

        $result = $this->webhook->handle($provider, $body, $request->header('X-Signature'));
        if ($result === null) {
            return $this->fail('Data tidak ditemukan.', 404);
        }

        return $this->ok(['status' => $result['outcome']]);
    }
}
