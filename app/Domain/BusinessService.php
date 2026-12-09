<?php

declare(strict_types=1);

namespace App\Domain;

/** Negocios de la plataforma (solo el superadministrador). */
final class BusinessService
{
    /** Todos los negocios, con miembros, facturas y saldo pendiente. */
    public static function list(): array
    {
        return Database::all(
            'SELECT b.*,
               (SELECT COUNT(*) FROM memberships m JOIN users u ON u.id = m.user_id
                 WHERE m.business_id = b.id AND m.active = 1 AND u.active = 1) AS members,
               (SELECT COUNT(*) FROM invoices i WHERE i.business_id = b.id AND i.deleted_at IS NULL) AS invoices,
               (SELECT COUNT(*) FROM invoices i WHERE i.business_id = b.id AND i.deleted_at IS NULL AND i.paid = 0) AS open_invoices
             FROM businesses b ORDER BY b.active DESC, b.name',
        );
    }

    public static function find(int $id): array
    {
        $b = Database::one('SELECT * FROM businesses WHERE id = ?', [$id]);
        if ($b === null) {
            throw new ApiException(404, 'Negocio no encontrado.');
        }
        return $b;
    }

    /**
     * Crea un negocio. Opcionalmente con su primer administrador (cuenta
     * nueva) y añadiendo como administrador a quien lo crea.
     */
    public static function create(string $name, array $creator, bool $includeCreator, ?array $admin = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new ApiException(422, 'Indica el nombre del negocio (máximo 150 caracteres).');
        }
        if (!$includeCreator && $admin === null) {
            throw new ApiException(422, 'El negocio necesita al menos un administrador.');
        }
        return Database::transaction(function () use ($name, $creator, $includeCreator, $admin) {
            Database::exec('INSERT INTO businesses (name) VALUES (?)', [$name]);
            $id = (int) Database::pdo()->lastInsertId();
            Database::exec('INSERT INTO issuer (business_id, name, rev) VALUES (?, ?, ?)',
                [$id, $name, Database::nextRev($id)]);
            RoleService::createDefaults($id);
            if ($includeCreator) {
                self::addMember($id, (int) $creator['id'], 'admin');
            }
            if ($admin !== null) {
                UserService::create($id, $admin['name'] ?? '', $admin['username'] ?? '', $admin['password'] ?? '', 'admin');
            }
            return self::find($id);
        });
    }

    /**
     * Alta del propio cliente ("Crear cuenta"): negocio nuevo, sin activar hasta que
     * pague, y su primer usuario con el rol Vendedor, que aquí también puede
     * configurar los datos del negocio. Devuelve [id negocio, id usuario].
     */
    public static function register(string $businessName, string $name, string $username, string $password): array
    {
        $businessName = Validate::text($businessName, 'El nombre del negocio', 150, true);
        $name = Validate::text($name, 'Tu nombre', 120, true);
        return Database::transaction(function () use ($businessName, $name, $username, $password) {
            Database::exec('INSERT INTO businesses (name) VALUES (?)', [$businessName]);
            $id = (int) Database::pdo()->lastInsertId();
            Database::exec('INSERT INTO issuer (business_id, name, rev) VALUES (?, ?, ?)',
                [$id, $businessName, Database::nextRev($id)]);
            [, $sellerRoleId] = RoleService::createDefaults($id, Permissions::SELF_REGISTERED);
            $user = UserService::create($id, $name, $username, $password, $sellerRoleId);
            return [$id, (int) $user['id']];
        });
    }

    public static function update(int $id, array $changes): array
    {
        self::find($id);
        if (array_key_exists('name', $changes)) {
            $name = trim((string) $changes['name']);
            if ($name === '' || mb_strlen($name) > 150) {
                throw new ApiException(422, 'Indica el nombre del negocio (máximo 150 caracteres).');
            }
            Database::exec('UPDATE businesses SET name = ? WHERE id = ?', [$name, $id]);
        }
        if (array_key_exists('active', $changes)) {
            Database::exec('UPDATE businesses SET active = ? WHERE id = ?', [$changes['active'] ? 1 : 0, $id]);
        }
        return self::find($id);
    }

    /**
     * Elimina un negocio y todo lo suyo: facturas, pagos, emisor y equipo. No se
     * puede deshacer. Hay que confirmar escribiendo su nombre exacto.
     *
     * Las cuentas que solo trabajaban aquí también se borran, salvo la del
     * superadministrador y las que aparecen como autoras en otros negocios.
     */
    public static function delete(int $id, string $confirmation): array
    {
        $business = self::find($id);
        if (trim($confirmation) !== $business['name']) {
            throw new ApiException(422, 'Escribe el nombre exacto del negocio para confirmar que quieres eliminarlo.');
        }
        return Database::transaction(function () use ($id) {
            $members = array_column(Database::all('SELECT user_id FROM memberships WHERE business_id = ?', [$id]), 'user_id');
            $payments = (int) Database::one('SELECT COUNT(*) AS n FROM payments WHERE business_id = ?', [$id])['n'];
            $invoices = (int) Database::one('SELECT COUNT(*) AS n FROM invoices WHERE business_id = ?', [$id])['n'];
            Database::exec('DELETE FROM payments WHERE business_id = ?', [$id]);
            Database::exec('DELETE FROM invoices WHERE business_id = ?', [$id]);
            Database::exec('DELETE pi FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE p.business_id = ?', [$id]);
            Database::exec('DELETE FROM purchases WHERE business_id = ?', [$id]);
            Database::exec('DELETE FROM products WHERE business_id = ?', [$id]);
            Database::exec('DELETE FROM issuer WHERE business_id = ?', [$id]);
            Database::exec('DELETE FROM memberships WHERE business_id = ?', [$id]);
            Database::exec('DELETE FROM roles WHERE business_id = ?', [$id]);
            Database::exec('UPDATE users SET last_business_id = NULL WHERE last_business_id = ?', [$id]);
            $accounts = 0;
            foreach ($members as $userId) {
                $accounts += self::deleteOrphanAccount((int) $userId) ? 1 : 0;
            }
            Database::exec('DELETE FROM businesses WHERE id = ?', [$id]);
            return ['invoices' => $invoices, 'payments' => $payments, 'accounts' => $accounts];
        });
    }

    private static function deleteOrphanAccount(int $userId): bool
    {
        $inUse = Database::one(
            'SELECT u.is_superadmin
               OR EXISTS (SELECT 1 FROM memberships m WHERE m.user_id = u.id)
               OR EXISTS (SELECT 1 FROM invoices i WHERE i.created_by = u.id OR i.voided_by = u.id)
               OR EXISTS (SELECT 1 FROM payments p WHERE p.created_by = u.id OR p.voided_by = u.id) AS used
             FROM users u WHERE u.id = ?',
            [$userId],
        );
        if ($inUse === null || $inUse['used']) {
            return false;
        }
        Database::exec('DELETE FROM users WHERE id = ?', [$userId]);
        return true;
    }

    /** Añade (o reactiva) a un usuario existente en un negocio con un rol (id, 'admin' o 'member'). */
    public static function addMember(int $businessId, int $userId, mixed $role): void
    {
        Database::exec(
            'INSERT INTO memberships (user_id, business_id, role_id) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), active = 1',
            [$userId, $businessId, RoleService::resolve($businessId, $role)],
        );
    }

    public static function addMemberByUsername(int $businessId, string $username, mixed $role): array
    {
        self::find($businessId);
        $user = Database::one('SELECT * FROM users WHERE username = ?', [trim($username)]);
        if ($user === null) {
            throw new ApiException(404, 'No existe ningún usuario con ese nombre de usuario.');
        }
        self::addMember($businessId, (int) $user['id'], $role);
        return $user;
    }
}
