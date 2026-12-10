<?php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Controllers\Api\AuthController;
use App\Http\Middleware\EnsureUserIsAdmin;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'member' => \App\Http\Middleware\EnsureAppMember::class,
            'legal' => \App\Http\Middleware\EnsureLegalPartner::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isAuth = fn (Request $request): bool => str_starts_with(
            $request->route()?->getActionName() ?? '', AuthController::class.'@'
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isAuth) {
            if ($isAuth($request)) {
                return response()->json(['message' => __('Unauthenticated.')], 401);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($isAuth) {
            if ($isAuth($request)) {
                return response()->json(['message' => __('Too Many Attempts.')], 429, $e->getHeaders());
            }
        });

        $exceptions->render(function (ConnectionException|RequestException $e, Request $request) use ($isAuth) {
            if ($isAuth($request)) {
                return response()->json(['message' => 'Serviço de autenticação temporariamente indisponível. Tente novamente mais tarde.'], 503);
            }
        });
    })
    ->create();
