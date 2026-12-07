<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\ApiException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comportamiento de la API de la app, igual que antes de Laravel:
 * CORS abierto, OPTIONS → 204, cuerpo JSON obligatorio si lo hay, y JSON
 * de respuesta con acentos sin escapar y decimales como 100.0.
 */
final class ApiFormat
{
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;
    public const HEADERS = ['Content-Type' => 'application/json; charset=utf-8'];

    public function handle(Request $request, Closure $next): Response
    {
        if (self::isPortal($request)) {
            return $next($request);
        }
        if ($request->isMethod('OPTIONS')) {
            return self::cors(response('', 204));
        }
        // Los archivos (comprobantes, QR) llegan como multipart; el resto, en JSON.
        $raw = str_contains((string) $request->header('Content-Type'), 'multipart/form-data') ? '' : $request->getContent();
        if ($raw !== '' && !is_array(json_decode($raw, true))) {
            throw new ApiException(400, 'El cuerpo de la petición no es JSON válido.');
        }
        return self::cors($next($request));
    }

    /** El portal antiguo (/admin) y el frontend web (/app) no son parte de la API. */
    public static function isPortal(Request $request): bool
    {
        $path = '/' . ltrim($request->path(), '/');
        foreach (['/admin', '/app'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }

    /** Error de la API: {"error": "..."} con su código. */
    public static function error(int $status, string $message): JsonResponse
    {
        return self::cors(new JsonResponse(['error' => $message], $status, self::HEADERS, self::JSON_FLAGS));
    }

    public static function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PATCH, DELETE, OPTIONS');
        return $response;
    }
}
