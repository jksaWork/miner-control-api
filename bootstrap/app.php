<?php

use App\Exceptions\CustomerHasMinersException;
use App\Exceptions\InvalidConfirmationCodeException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum token abilities: "admin" / "customer".
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API always answers in JSON, even without an Accept header.
        $exceptions->shouldRenderJsonWhen(function (Request $request) {
            $isApiRoute = $request->is('api/*');

            return $isApiRoute || $request->expectsJson();
        });

        // Business errors: the one place where they become HTTP codes.
        $exceptions->render(function (InvalidConfirmationCodeException $exception) {
            $body = ['message' => $exception->getMessage()];

            return response()->json($body, Response::HTTP_UNPROCESSABLE_ENTITY); // 422
        });

        $exceptions->render(function (CustomerHasMinersException $exception) {
            $body = ['message' => $exception->getMessage()];

            return response()->json($body, Response::HTTP_CONFLICT); // 409
        });

        // Same 404 body for "does not exist" and "not yours", without model class names.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null; // web routes keep Laravel's normal 404 page
            }

            $body = ['message' => 'Not found.'];

            return response()->json($body, Response::HTTP_NOT_FOUND);
        });

        // Expected HTTP errors (403 wrong token type, 405, 429 too many requests, ...)
        // answer with their message only, also when APP_DEBUG is on. Without this,
        // debug mode adds the exception class, file, line and stack trace to them.
        // Unexpected errors (500) keep Laravel's normal debug output.
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $status = $exception->getStatusCode();
            $message = $exception->getMessage() ?: Response::$statusTexts[$status];
            $body = ['message' => $message];

            // Keeps headers such as Retry-After and X-RateLimit-* on a 429.
            return response()->json($body, $status, $exception->getHeaders());
        });

        // Expected outcomes, not bugs: keep them out of the error log.
        $exceptions->dontReport([
            InvalidConfirmationCodeException::class,
            CustomerHasMinersException::class,
        ]);
    })->create();
