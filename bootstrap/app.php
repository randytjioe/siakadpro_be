<?php

use App\Http\Middleware\CaptureRequestContext;
use App\Http\Middleware\EnsureActiveRole;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\SecurityHeaders;
use App\Support\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active.role' => EnsureActiveRole::class,
            'password.changed' => EnsurePasswordChanged::class,
        ]);
        $middleware->append([CaptureRequestContext::class, SecurityHeaders::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Galat aturan bisnis bertipe -> HTTP di satu tempat (rules/03).
        $exceptions->render(function (DomainException $e) {
            $body = ['message' => $e->getMessage()];
            if ($e->errors !== []) {
                $body['errors'] = $e->errors;
            }
            if ($e->errorCode !== null) {
                $body['code'] = $e->errorCode;
            }

            return response()->json($body, $e->status());
        });

        // Pesan Indonesia seragam untuk 401/403/404/429 (rules/15).
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json(['message' => 'Anda belum masuk atau sesi telah berakhir.'], 401);
        });
        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException $e, Request $request) {
            return response()->json(['message' => 'Anda tidak memiliki akses ke sumber daya ini.'], 403);
        });
        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            return response()->json(['message' => 'Data tidak ditemukan.'], 404);
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            return response()->json(
                ['message' => 'Terlalu banyak percobaan. Coba lagi beberapa saat lagi.'],
                429,
                $e->getHeaders(),
            );
        });
    })->create();
