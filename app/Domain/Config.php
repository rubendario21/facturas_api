<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Ajustes de Vendora (clave de sesiones, duración de los tokens, zona
 * horaria). Vienen de config/vendora.php, que los lee del .env.
 */
final class Config
{
    /** Lee un valor con notación de puntos: Config::get('access_ttl'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        return config("vendora.$key", $default);
    }
}
