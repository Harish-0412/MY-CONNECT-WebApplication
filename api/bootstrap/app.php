<?php

use App\Identity\LastActiveSuperAdmin;
use App\Identity\StructureInUse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_FOR,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (UniqueConstraintViolationException $exception, Request $request): ?JsonResponse {
            return $request->is('api/v1/workforce/*') ? response()->json([], 409) : null;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if (! $request->is('api/*') || ! $response instanceof JsonResponse || $response->isSuccessful()) {
                return $response;
            }

            $status = $response->getStatusCode();
            [$code, $message] = match ($status) {
                400 => ['BAD_REQUEST', 'The request could not be read.'],
                401 => ['UNAUTHENTICATED', 'Sign in to continue.'],
                403 => ['FORBIDDEN', 'This action is unavailable in your workspace.'],
                404 => ['NOT_FOUND', 'The requested resource could not be found.'],
                405 => ['METHOD_NOT_ALLOWED', 'This request method is unavailable for the resource.'],
                409 => ['CONFLICT', 'The resource changed. Refresh and try again.'],
                419 => ['CSRF_TOKEN_MISMATCH', 'Refresh your session and try again.'],
                422 => ['VALIDATION_FAILED', 'Check the submitted values.'],
                429 => ['RATE_LIMITED', 'Wait briefly and try again.'],
                503 => ['SERVICE_UNAVAILABLE', 'The service is temporarily unavailable.'],
                default => ['INTERNAL_ERROR', 'The service could not complete the request.'],
            };
            if ($exception instanceof LastActiveSuperAdmin) {
                [$code, $message] = ['LAST_ACTIVE_SUPER_ADMIN', $exception->getMessage()];
            }
            if ($exception instanceof StructureInUse) {
                [$code, $message] = ['STRUCTURE_IN_USE', $exception->getMessage()];
            }
            $error = ['code' => $code, 'message' => $message];
            if ($status === 422 && isset($response->getData(true)['errors'])) {
                $error['fields'] = $response->getData(true)['errors'];
            }
            $response->setData(['error' => $error]);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        });
    })->create();
