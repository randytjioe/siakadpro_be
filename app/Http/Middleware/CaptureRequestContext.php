<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mengisi konteks permintaan (IP) untuk jejak audit tanpa membuat Service menyentuh request(). */
class CaptureRequestContext
{
    public function __construct(private readonly RequestContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->ip = $request->ip();

        return $next($request);
    }
}
