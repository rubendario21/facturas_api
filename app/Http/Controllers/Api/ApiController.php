<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Auth;
use App\Http\Middleware\ApiFormat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Lectura del cuerpo JSON y del token, como hacía la API antes de Laravel. */
abstract class ApiController
{
    /**
     * Respuesta JSON con el mismo formato de antes (acentos sin escapar,
     * decimales como 100.0). Se codifica aquí y no después, porque al volver
     * a codificar se perdería el ".0" de los decimales.
     */
    protected function json(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ApiFormat::HEADERS, ApiFormat::JSON_FLAGS);
    }

    /** Cuerpo JSON de la petición (vacío si no hay). */
    protected function body(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        return is_array($data) ? $data : [];
    }

    /** Campo de texto del cuerpo, recortado. */
    protected function str(Request $request, string $key, string $default = ''): string
    {
        $value = $this->body($request)[$key] ?? $default;
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /** Token "Bearer" de la cabecera Authorization. */
    protected function token(Request $request): ?string
    {
        $header = (string) $request->header('Authorization', '');
        return preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : null;
    }

    /** Usuario de la sesión (con su negocio y permisos). */
    protected function user(Request $request): array
    {
        return Auth::requireUser($this->token($request));
    }

    protected function permission(Request $request, string $permission): array
    {
        return Auth::requirePermission($this->token($request), $permission);
    }

    protected function superadmin(Request $request): array
    {
        return Auth::requireSuperadmin($this->token($request));
    }
}
