<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a load balancer or TLS proxy: its address, so https and client IPs are seen.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : explode(',', $proxies));
        }

        $middleware->redirectGuestsTo('/login');
        $middleware->redirectUsersTo('/');

        $middleware->web(append: [
            HandleInertiaRequests::class,
            SecurityHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Pages show errors with the shared frontend's Error page. Local 500s keep Laravel's
        // debug page; JSON requests keep JSON.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();
            if ($request->expectsJson() || $request->is('api/*') || ! in_array($status, [403, 404, 419, 429, 500, 503])
                || ($status === 500 && app()->hasDebugModeEnabled())) {
                return $response;
            }

            return Inertia::render('Error', ['error' => [
                'status' => $status,
                'message' => $e instanceof HttpExceptionInterface && $e->getMessage() !== '' ? $e->getMessage() : '',
            ]])->toResponse($request)->setStatusCode($status);
        });

        // The dashboard shows the message: an unknown id gets the same words as someone else's.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/bookmarks/*')) {
                return response()->json(['message' => '북마크를 찾을 수 없습니다'], 404);
            }
        });
    })->create();
