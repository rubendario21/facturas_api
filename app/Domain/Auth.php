<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Sesiones con tokens JWT ligadas a un negocio: uno corto para las peticiones
 * y otro renovable.
 *
 * Un "contexto" es la fila del usuario más el negocio en el que trabaja ahora
 * (business_id, business_name), su rol en él y los permisos de ese rol
 * (permissions; ver Permissions y RoleService). El resto de la API usa siempre
 * el contexto, así que las reglas se aplican negocio a negocio.
 */
final class Auth
{
    /** Contexto del usuario en un negocio, o null si no tiene acceso a él. */
    public static function context(array $user, int $businessId): ?array
    {
        $row = Database::one(
            'SELECT b.id, b.name, b.active AS business_active, m.active AS member_active,
                    r.id AS role_id, r.name AS role_name, r.is_admin, r.permissions
             FROM businesses b
             LEFT JOIN memberships m ON m.business_id = b.id AND m.user_id = ?
             LEFT JOIN roles r ON r.id = m.role_id
             WHERE b.id = ?',
            [$user['id'], $businessId],
        );
        if ($row === null || !$row['business_active']) {
            return null;
        }
        if ($row['role_id'] === null || !$row['member_active']) {
            return null;
        }
        return array_merge($user, [
            'business_id' => (int) $row['id'],
            'business_name' => $row['name'],
        ], self::rolePart((int) $row['role_id'], $row['role_name'], (bool) $row['is_admin'], $row['permissions']));
    }

    /**
     * Rol y permisos de un contexto. Además de la lista de permisos se calculan
     * los campos de antes de los roles (role, web_access, can_void, reports),
     * que siguen usando el portal y las versiones anteriores de la app.
     */
    public static function rolePart(?int $roleId, string $roleName, bool $isAdmin, ?string $stored): array
    {
        $permissions = RoleService::permissionsOf($isAdmin, $stored);
        return [
            'role' => $isAdmin ? 'admin' : 'member',
            'role_id' => $roleId,
            'role_name' => $roleName,
            'permissions' => $permissions,
            'web_access' => in_array('web', $permissions, true),
            'can_void' => in_array('anular', $permissions, true),
            'reports' => Permissions::reportKeys($permissions),
        ];
    }

    /** ¿Tiene el contexto este permiso en su negocio? */
    public static function can(?array $ctx, string $permission): bool
    {
        return $ctx !== null && in_array($permission, $ctx['permissions'] ?? [], true);
    }

    /** Negocios activos en los que el usuario es miembro activo. */
    public static function businessesOf(int $userId): array
    {
        return array_map(fn($r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'role' => $r['is_admin'] ? 'admin' : 'member',
            'role_name' => $r['role_name'],
        ], Database::all(
            'SELECT b.id, b.name, r.is_admin, r.name AS role_name
             FROM memberships m JOIN businesses b ON b.id = m.business_id JOIN roles r ON r.id = m.role_id
             WHERE m.user_id = ? AND m.active = 1 AND b.active = 1 ORDER BY b.name',
            [$userId],
        ));
    }

    /**
     * Negocio con el que entra el usuario: el pedido, el último que usó o el
     * primero disponible. Null si no tiene acceso a ninguno.
     */
    public static function defaultContext(array $user, ?int $requested = null): ?array
    {
        foreach ([$requested, $user['last_business_id'] ?? null] as $candidate) {
            if ($candidate && ($ctx = self::context($user, (int) $candidate))) {
                return $ctx;
            }
        }
        $first = self::businessesOf((int) $user['id'])[0] ?? null;
        return $first ? self::context($user, $first['id']) : null;
    }

    public static function session(array $ctx): array
    {
        $secret = (string) Config::get('jwt_secret');
        $accessTtl = (int) Config::get('access_ttl', 3600);
        $refreshTtl = (int) Config::get('refresh_ttl_days', 90) * 86400;
        $claims = [
            'sub' => (int) $ctx['id'],
            'bid' => (int) $ctx['business_id'],
            'ver' => (int) $ctx['token_version'],
        ];
        Database::exec('UPDATE users SET last_business_id = ? WHERE id = ?', [$ctx['business_id'], $ctx['id']]);

        return [
            'access_token' => Jwt::encode($claims + ['typ' => 'access', 'exp' => time() + $accessTtl], $secret),
            'refresh_token' => Jwt::encode($claims + ['typ' => 'refresh', 'exp' => time() + $refreshTtl], $secret),
            'expires_in' => $accessTtl,
            'user' => self::publicUser($ctx),
            'business' => ['id' => (int) $ctx['business_id'], 'name' => $ctx['business_name']],
            'businesses' => self::businessesOf((int) $ctx['id']),
            // La app abre solo el módulo de pago si la cuenta está inactiva.
            'subscription' => SubscriptionService::forUser($ctx),
        ];
    }

    /** Valida un token del tipo indicado y devuelve el contexto del usuario. */
    public static function userFromToken(?string $token, string $type): array
    {
        $payload = $token ? Jwt::decode($token, (string) Config::get('jwt_secret')) : null;
        if ($payload === null || ($payload['typ'] ?? '') !== $type) {
            throw new ApiException(401, 'Sesión no válida o caducada.');
        }
        $user = Database::one('SELECT * FROM users WHERE id = ?', [(int) $payload['sub']]);
        if ($user === null || !$user['active'] || (int) $user['token_version'] !== (int) $payload['ver']) {
            throw new ApiException(401, 'Sesión no válida o caducada.');
        }
        // Quitado del negocio, negocio desactivado...: la sesión deja de valer.
        $ctx = self::context($user, (int) ($payload['bid'] ?? 0));
        if ($ctx === null) {
            throw new ApiException(401, 'Ya no tienes acceso a este negocio.');
        }
        return $ctx;
    }

    public static function requireUser(?string $token): array
    {
        return self::userFromToken($token, 'access');
    }

    public static function requirePermission(?string $token, string $permission): array
    {
        $ctx = self::requireUser($token);
        if (!self::can($ctx, $permission)) {
            throw new ApiException(403, 'Tu rol no tiene permiso para esto: ' . Permissions::label($permission) . '.');
        }
        return $ctx;
    }

    public static function requireSuperadmin(?string $token): array
    {
        $ctx = self::requireUser($token);
        if (!$ctx['is_superadmin']) {
            throw new ApiException(403, 'Solo el superadministrador puede hacer esto.');
        }
        return $ctx;
    }

    /** Datos públicos de un usuario (con su rol en el negocio, si lo hay). */
    public static function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'name' => $user['name'],
            'username' => $user['username'],
            'role' => $user['role'] ?? 'member',
            'role_id' => isset($user['role_id']) ? (int) $user['role_id'] : null,
            'role_name' => $user['role_name'] ?? null,
            'permissions' => $user['permissions'] ?? [],
            'active' => (bool) $user['active'],
            'is_superadmin' => (bool) ($user['is_superadmin'] ?? false),
            'web_access' => (bool) ($user['web_access'] ?? false),
            'can_void' => (bool) ($user['can_void'] ?? false),
            'reports' => $user['reports'] ?? [],
        ];
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function validatePassword(string $password): void
    {
        if (mb_strlen($password) < 6) {
            throw new ApiException(422, 'La contraseña debe tener al menos 6 caracteres.');
        }
    }

    public static function validateUsername(string $username): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
            throw new ApiException(422, 'El usuario debe tener entre 3 y 60 caracteres (letras, números, punto, guion).');
        }
    }
}
