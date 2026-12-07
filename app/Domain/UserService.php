<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Equipo de un negocio, compartido por la API y el portal web.
 *
 * Cada persona tiene una cuenta (users) y pertenece a uno o varios negocios
 * (memberships) con un rol de ese negocio (roles) en cada uno, que le da sus
 * permisos. Activo = cuenta activa y miembro activo en el negocio.
 *
 * Para que nadie se dé más permisos de los que tiene:
 * - solo un administrador (rol Administrador) o el superadministrador asigna
 *   o quita el rol Administrador y edita a quien lo tiene;
 * - nadie cambia su propio rol (salvo el superadministrador).
 */
final class UserService
{
    private const MEMBER_SELECT = '
        SELECT u.id, u.name, u.username, u.is_superadmin, u.token_version, u.created_at,
               (m.active AND u.active) AS active, r.id AS role_id, r.name AS role_name, r.is_admin, r.permissions,
               (SELECT COUNT(*) FROM memberships x WHERE x.user_id = u.id) AS business_count
        FROM memberships m JOIN users u ON u.id = m.user_id JOIN roles r ON r.id = m.role_id
        WHERE m.business_id = ?';

    public static function list(int $businessId): array
    {
        return array_map([self::class, 'withRole'],
            Database::all(self::MEMBER_SELECT . ' ORDER BY active DESC, r.is_admin DESC, r.name, u.name', [$businessId]));
    }

    public static function find(int $businessId, int $id): array
    {
        $user = Database::one(self::MEMBER_SELECT . ' AND u.id = ?', [$businessId, $id]);
        if ($user === null) {
            throw new ApiException(404, 'Usuario no encontrado.');
        }
        return self::withRole($user);
    }

    /** Fila de la base → con los permisos de su rol ya calculados. */
    private static function withRole(array $user): array
    {
        return array_merge($user, Auth::rolePart((int) $user['role_id'], $user['role_name'],
            (bool) $user['is_admin'], $user['permissions']));
    }

    /**
     * Crea una cuenta nueva y la añade al negocio con el rol indicado (id del
     * rol, o 'admin' / 'member'). $editor es quien la crea (null: el sistema).
     */
    public static function create(int $businessId, string $name, string $username, string $password, mixed $role,
                                  ?array $editor = null): array
    {
        $name = trim($name);
        $username = trim($username);
        if ($name === '') {
            throw new ApiException(422, 'Indica el nombre.');
        }
        Auth::validateUsername($username);
        Auth::validatePassword($password);
        $roleId = RoleService::resolve($businessId, $role);
        if ($editor !== null && self::isAdminRole($roleId) && !self::managesAdmins($editor)) {
            throw new ApiException(403, 'Solo un administrador puede asignar el rol Administrador.');
        }
        if (Database::one('SELECT id FROM users WHERE username = ?', [$username])) {
            throw new ApiException(409, 'Ese nombre de usuario ya existe.');
        }
        Database::exec(
            'INSERT INTO users (name, username, password_hash, last_business_id) VALUES (?, ?, ?, ?)',
            [$name, $username, Auth::hashPassword($password), $businessId],
        );
        $id = (int) Database::pdo()->lastInsertId();
        Database::exec('INSERT INTO memberships (user_id, business_id, role_id) VALUES (?, ?, ?)',
            [$id, $businessId, $roleId]);
        return self::find($businessId, $id);
    }

    /**
     * Cambios admitidos: name, password (restablecer), role_id (o role:
     * 'admin' / 'member') y active (en este negocio). Quien edita ($editor)
     * solo puede cambiar el nombre o la contraseña de una cuenta que pertenezca
     * únicamente a su negocio; las cuentas compartidas con otros negocios solo
     * las toca el superadministrador.
     */
    public static function update(int $businessId, array $editor, int $id, array $changes): array
    {
        $user = self::find($businessId, $id);
        $isSelf = (int) $editor['id'] === $id;
        $touchesAccount = (isset($changes['name']) && trim((string) $changes['name']) !== $user['name'])
            || (isset($changes['password']) && $changes['password'] !== '');
        if ($touchesAccount && !$isSelf && !$editor['is_superadmin']
            && ((int) $user['business_count'] > 1 || $user['is_superadmin'])) {
            throw new ApiException(403,
                'Este usuario también trabaja en otros negocios: solo el superadministrador puede cambiar su nombre o contraseña.');
        }
        if ($user['role'] === 'admin' && !$isSelf && !self::managesAdmins($editor)) {
            throw new ApiException(403, 'Solo un administrador puede modificar a otro administrador.');
        }

        $requested = $changes['role_id'] ?? $changes['role'] ?? null;
        $roleId = $requested === null ? (int) $user['role_id'] : RoleService::resolve($businessId, $requested);
        if ($roleId !== (int) $user['role_id']) {
            if ($isSelf && !$editor['is_superadmin']) {
                throw new ApiException(422, 'No puedes cambiar tu propio rol. Pídeselo a un administrador.');
            }
            if (self::isAdminRole($roleId) && !self::managesAdmins($editor)) {
                throw new ApiException(403, 'Solo un administrador puede asignar el rol Administrador.');
            }
        }
        $active = array_key_exists('active', $changes) ? (bool) $changes['active'] : (bool) $user['active'];

        if ($user['role'] === 'admin' && $user['active'] && (!self::isAdminRole($roleId) || !$active)) {
            self::assertAnotherAdmin($businessId);
        }
        // Desactivar a alguien solo le quita el acceso a este negocio.
        Database::exec('UPDATE memberships SET role_id = ?, active = ? WHERE user_id = ? AND business_id = ?',
            [$roleId, $active ? 1 : 0, $id, $businessId]);
        if ($active && !$user['active']) {
            Database::exec('UPDATE users SET active = 1 WHERE id = ?', [$id]);
        }

        $fields = [];
        $params = [];
        if (array_key_exists('name', $changes)) {
            $name = trim((string) $changes['name']);
            if ($name === '') {
                throw new ApiException(422, 'El nombre no puede quedar vacío.');
            }
            $fields[] = 'name = ?';
            $params[] = $name;
        }
        if (isset($changes['password']) && $changes['password'] !== '') {
            Auth::validatePassword((string) $changes['password']);
            // Cambiar la contraseña cierra todas sus sesiones abiertas.
            $fields[] = 'password_hash = ?';
            $params[] = Auth::hashPassword((string) $changes['password']);
            $fields[] = 'token_version = token_version + 1';
        }
        if ($fields !== []) {
            $params[] = $id;
            Database::exec('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);
        }
        return self::find($businessId, $id);
    }

    /**
     * Quita a una persona del negocio. Solo se borra su pertenencia aquí: la
     * cuenta sigue existiendo (puede estar en otros negocios) y las facturas y
     * pagos que registró se conservan con su nombre.
     */
    public static function removeFromBusiness(int $businessId, array $editor, int $id): void
    {
        $user = self::find($businessId, $id);
        if ((int) $editor['id'] === $id && !$editor['is_superadmin']) {
            throw new ApiException(422, 'No puedes quitarte a ti mismo del negocio.');
        }
        if ($user['is_superadmin'] && !$editor['is_superadmin']) {
            throw new ApiException(403, 'Solo el superadministrador puede quitar a esta persona del negocio.');
        }
        if ($user['role'] === 'admin' && !self::managesAdmins($editor)) {
            throw new ApiException(403, 'Solo un administrador puede quitar a otro administrador.');
        }
        if ($user['role'] === 'admin' && $user['active']) {
            self::assertAnotherAdmin($businessId);
        }
        Database::exec('DELETE FROM memberships WHERE user_id = ? AND business_id = ?', [$id, $businessId]);
    }

    /** Siempre debe quedar al menos un administrador activo en el negocio. */
    private static function assertAnotherAdmin(int $businessId): void
    {
        $admins = (int) Database::one(
            'SELECT COUNT(*) AS n FROM memberships m JOIN users u ON u.id = m.user_id JOIN roles r ON r.id = m.role_id
             WHERE m.business_id = ? AND r.is_admin = 1 AND m.active = 1 AND u.active = 1',
            [$businessId],
        )['n'];
        if ($admins <= 1) {
            throw new ApiException(422, 'Debe quedar al menos un administrador activo en el negocio.');
        }
    }

    /** ¿Puede esta persona asignar, quitar o editar administradores? */
    private static function managesAdmins(array $editor): bool
    {
        return !empty($editor['is_superadmin']) || ($editor['role'] ?? '') === 'admin';
    }

    private static function isAdminRole(int $roleId): bool
    {
        return (bool) (Database::one('SELECT is_admin FROM roles WHERE id = ?', [$roleId])['is_admin'] ?? false);
    }

    /** Cambio de la propia contraseña (cierra las sesiones en otros dispositivos). */
    public static function changeOwnPassword(int $userId, string $current, string $new): array
    {
        $user = Database::one('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null || !password_verify($current, $user['password_hash'])) {
            throw new ApiException(422, 'La contraseña actual no es correcta.');
        }
        Auth::validatePassword($new);
        Database::exec('UPDATE users SET password_hash = ?, token_version = token_version + 1 WHERE id = ?',
            [Auth::hashPassword($new), $userId]);
        return Database::one('SELECT * FROM users WHERE id = ?', [$userId]);
    }
}
