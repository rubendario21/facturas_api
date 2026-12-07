<?php

use App\Domain\ApiException;
use App\Http\Middleware\ApiFormat;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        using: function () {
            // Ni la API ni el portal antiguo usan el grupo "web" (sesión de Laravel y CSRF).
            Route::group([], base_path('routes/web.php'));
            Route::group([], base_path('routes/api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Antes del enrutado, para que OPTIONS y los 404 lleven también CORS.
        $middleware->prepend(ApiFormat::class);
        // El cuerpo se lee tal cual (como antes): sin recortar ni convertir "" en null.
        $middleware->remove([
            \Illuminate\Foundation\Http\Middleware\TrimStrings::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Los errores esperados de la API no van al log.
        $exceptions->dontReport([ApiException::class]);

        $exceptions->render(function (Throwable $e, Request $request) {
            if (ApiFormat::isPortal($request)) {
                return null;
            }
            return match (true) {
                $e instanceof ApiException => ApiFormat::error($e->status, $e->getMessage()),
                $e instanceof NotFoundHttpException => ApiFormat::error(404, 'Ruta no encontrada.'),
                $e instanceof MethodNotAllowedHttpException => ApiFormat::error(405, 'Método no permitido.'),
                $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500
                    => ApiFormat::error($e->getStatusCode(), $e->getMessage() ?: 'Petición no válida.'),
                // El detalle va al log del servidor, nunca al cliente.
                default => ApiFormat::error(500, 'Error interno del servidor.'),
            };
        });
    })->create();
