<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Roles de un negocio. Cada negocio tiene los suyos; a cada persona del equipo
 * se le asigna uno y recibe sus permisos.
 *
 * El rol "Administrador" (is_admin = 1) se crea con el negocio, tiene siempre
 * todos los permisos y no se puede editar ni eliminar: así nunca queda un
 * negocio sin nadie que pueda gestionarlo.
 */
final class RoleService
{
    public const ADMIN_NAME = 'Administrador';
    public const SELLER_NAME = 'Vendedor';

    /** Roles del negocio con cuántas personas tienen cada uno. */
    public static function list(int $businessId): array
    {
        return array_map([self::class, 'out'], Database::all(
            'SELECT r.*, (SELECT COUNT(*) FROM memberships m WHERE m.role_id = r.id) AS members
             FROM roles r WHERE r.business_id = ? ORDER BY r.is_admin DESC, r.name',
            [$businessId],
        ));
    }

    public static function find(int $businessId, int $id): array
    {
        $row = Database::one(
            'SELECT r.*, (SELECT COUNT(*) FROM memberships m WHERE m.role_id = r.id) AS members
             FROM roles r WHERE r.id = ? AND r.business_id = ?',
            [$id, $businessId],
        );
        if ($row === null) {
            throw new ApiException(404, 'Rol no encontrado.');
        }
        return self::out($row);
    }

    public static function create(int $businessId, mixed $name, mixed $permissions): array
    {
        $name = self::name($businessId, $name, null);
        Database::exec('INSERT INTO roles (business_id, name, permissions) VALUES (?, ?, ?)',
            [$businessId, $name, Permissions::encode($permissions)]);
        return self::find($businessId, (int) Database::pdo()->lastInsertId());
    }

    public static function update(int $businessId, int $id, mixed $name, mixed $permissions): array
    {
        $role = self::find($businessId, $id);
        if ($role['is_admin']) {
            throw new ApiException(422, 'El rol Administrador tiene siempre todos los permisos y no se puede modificar.');
        }
        Database::exec('UPDATE roles SET name = ?, permissions = ? WHERE id = ?',
            [self::name($businessId, $name, $id), Permissions::encode($permissions), $id]);
        return self::find($businessId, $id);
    }

    public static function delete(int $businessId, int $id): void
    {
        $role = self::find($businessId, $id);
        if ($role['is_admin']) {
            throw new ApiException(422, 'El rol Administrador no se puede eliminar.');
        }
        if ($role['members'] > 0) {
            throw new ApiException(422, $role['members'] === 1
                ? 'Hay 1 persona con este rol: asígnale otro antes de eliminarlo.'
                : "Hay {$role['members']} personas con este rol: asígnales otro antes de eliminarlo.");
        }
        Database::exec('DELETE FROM roles WHERE id = ?', [$id]);
    }

    /** Roles con los que nace un negocio. Devuelve [id Administrador, id Vendedor]. */
    public static function createDefaults(int $businessId, array $sellerPermissions = Permissions::SELLER): array
    {
        Database::exec('INSERT INTO roles (business_id, name, is_admin, permissions) VALUES (?, ?, 1, \'\')',
            [$businessId, self::ADMIN_NAME]);
        $admin = (int) Database::pdo()->lastInsertId();
        Database::exec('INSERT INTO roles (business_id, name, permissions) VALUES (?, ?, ?)',
            [$businessId, self::SELLER_NAME, Permissions::encode($sellerPermissions)]);
        return [$admin, (int) Database::pdo()->lastInsertId()];
    }

    public static function adminRoleId(int $businessId): int
    {
        $row = Database::one('SELECT id FROM roles WHERE business_id = ? AND is_admin = 1 ORDER BY id LIMIT 1', [$businessId]);
        return $row ? (int) $row['id'] : self::createDefaults($businessId)[0];
    }

    /**
     * Rol pedido → id de un rol del negocio. Admite el id, o 'admin' / 'member'
     * (como antes de los roles: Administrador / Vendedor o el primer rol normal).
     */
    public static function resolve(int $businessId, mixed $role): int
    {
        if ($role === 'admin') {
            return self::adminRoleId($businessId);
        }
        if ($role === 'member' || $role === null || $role === '') {
            $row = Database::one(
                'SELECT id FROM roles WHERE business_id = ? AND is_admin = 0 ORDER BY name = ? DESC, id LIMIT 1',
                [$businessId, self::SELLER_NAME],
            );
            if ($row === null) {
                throw new ApiException(422, 'El negocio no tiene roles para miembros. Crea uno en Roles.');
            }
            return (int) $row['id'];
        }
        if (is_int($role) || (is_string($role) && ctype_digit($role))) {
            return (int) self::find($businessId, (int) $role)['id'];
        }
        throw new ApiException(422, 'Rol no válido.');
    }

    /** Permisos vigentes de un rol (el Administrador, todos). */
    public static function permissionsOf(bool $isAdmin, ?string $stored): array
    {
        return $isAdmin ? Permissions::all() : Permissions::decode($stored);
    }

    private static function name(int $businessId, mixed $name, ?int $exceptId): string
    {
        $name = Validate::text($name, 'El nombre del rol', 60, true);
        $taken = Database::one('SELECT id FROM roles WHERE business_id = ? AND name = ? AND id <> ?',
            [$businessId, $name, $exceptId ?? 0]);
        if ($taken) {
            throw new ApiException(409, 'Ya existe un rol con ese nombre en este negocio.');
        }
        return $name;
    }

    private static function out(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'is_admin' => (bool) $r['is_admin'],
            'permissions' => self::permissionsOf((bool) $r['is_admin'], $r['permissions']),
            'members' => (int) ($r['members'] ?? 0),
        ];
    }
}
