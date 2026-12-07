<?php

/*
| Ajustes propios de Vendora. Los valores reales van en el .env de cada
| servidor (nunca en el repositorio).
*/

return [
    // Clave para firmar las sesiones de la app (JWT). Debe ser la MISMA que
    // tenía el servidor antes (jwt_secret de config/config.php): así los
    // teléfonos con la sesión abierta siguen entrando sin volver a iniciar.
    // Para un servidor nuevo, genera una con:
    //   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'jwt_secret' => env('VENDORA_JWT_SECRET'),

    // Duración de la sesión corta (segundos) y de la renovable (días).
    'access_ttl' => (int) env('VENDORA_ACCESS_TTL', 3600),
    'refresh_ttl_days' => (int) env('VENDORA_REFRESH_TTL_DAYS', 90),

    // Zona horaria del negocio: define qué día es "hoy" en vencimientos e informes.
    'timezone' => env('APP_TIMEZONE', 'America/Bogota'),

    'subscriptions' => [
        // Bloquear la app a los negocios sin suscripción vigente (nuevos sin
        // activar o vencidos tras los días de gracia). El superadministrador
        // nunca se bloquea.
        'enforce' => (bool) env('SUBSCRIPTIONS_ENFORCE', true),
        // Lector del valor del comprobante: "claude" (visión de Claude) o
        // "fake" (solo para pruebas: lee "VALOR:<número>" del archivo).
        'receipt_reader' => env('RECEIPT_READER', 'claude'),
        'anthropic_api_key' => env('ANTHROPIC_API_KEY', ''),
        'anthropic_model' => env('RECEIPT_MODEL', 'claude-opus-5-5'),
    ],
];
