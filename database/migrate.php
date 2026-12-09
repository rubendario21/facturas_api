<?php

declare(strict_types=1);

/**
 * Actualiza una base de datos existente a la última versión del esquema.
 * Es seguro ejecutarlo varias veces: solo aplica lo que falte.
 *
 *   php database/migrate.php
 */

use App\Domain\Database;

// Arranca Laravel solo para tener la configuración (.env) y la conexión.
require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pdo = Database::pdo();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    id VARCHAR(80) PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB');

$columnExists = fn(string $table, string $column) => (bool) Database::one(
    'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
    [$table, $column],
);

$migrations = [
    // Varios negocios: un usuario puede pertenecer a varios, con un rol en cada
    // uno, y existe un superadministrador que crea negocios para sus clientes.
    '002_multi_negocio' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('businesses', 'active')) {
            $pdo->exec('ALTER TABLE businesses ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1');
        }
        if (!$columnExists('users', 'is_superadmin')) {
            $pdo->exec('ALTER TABLE users ADD COLUMN is_superadmin TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!$columnExists('users', 'last_business_id')) {
            $pdo->exec('ALTER TABLE users ADD COLUMN last_business_id INT UNSIGNED NULL');
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS memberships (
            user_id      INT UNSIGNED NOT NULL,
            business_id  INT UNSIGNED NOT NULL,
            role         ENUM(\'admin\',\'member\') NOT NULL DEFAULT \'member\',
            active       TINYINT(1) NOT NULL DEFAULT 1,
            web_access   TINYINT(1) NOT NULL DEFAULT 0,
            created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, business_id),
            KEY ix_memberships_business (business_id),
            CONSTRAINT fk_memberships_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_memberships_business FOREIGN KEY (business_id) REFERENCES businesses(id)
        ) ENGINE=InnoDB');

        if ($columnExists('users', 'business_id')) {
            // Cada usuario actual pasa a ser miembro de su negocio, con su rol.
            $pdo->exec('INSERT IGNORE INTO memberships (user_id, business_id, role, active)
                        SELECT id, business_id, role, active FROM users');
            $pdo->exec('UPDATE users SET last_business_id = business_id WHERE last_business_id IS NULL');
            // El primer administrador del primer negocio es el superadministrador.
            $first = Database::one('SELECT m.user_id FROM memberships m
                                    WHERE m.role = \'admin\' ORDER BY m.business_id, m.user_id LIMIT 1');
            if ($first) {
                Database::exec('UPDATE users SET is_superadmin = 1 WHERE id = ?', [$first['user_id']]);
            }
            $fk = Database::one('SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'users\'
                                   AND COLUMN_NAME = \'business_id\' AND REFERENCED_TABLE_NAME IS NOT NULL');
            if ($fk) {
                $pdo->exec("ALTER TABLE users DROP FOREIGN KEY `{$fk['CONSTRAINT_NAME']}`");
            }
            $pdo->exec('ALTER TABLE users DROP COLUMN business_id');
        }
        if ($columnExists('users', 'role')) {
            $pdo->exec('ALTER TABLE users DROP COLUMN role');
        }
    },
    // Anulación de facturas y pagos: se conservan en el historial con su
    // motivo, quién los anuló y cuándo.
    '003_anulaciones' => function () use ($pdo, $columnExists): void {
        foreach (['invoices', 'payments'] as $table) {
            if (!$columnExists($table, 'voided_at')) {
                $pdo->exec("ALTER TABLE $table
                    ADD COLUMN voided_at DATETIME NULL,
                    ADD COLUMN void_reason VARCHAR(255) NULL,
                    ADD COLUMN voided_by INT UNSIGNED NULL");
            }
        }
    },
    // Permiso por persona y negocio para anular facturas y pagos. Nadie lo
    // recibe de entrada: los administradores siempre pueden anular.
    '004_permiso_anular' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('memberships', 'can_void')) {
            $pdo->exec('ALTER TABLE memberships ADD COLUMN can_void TINYINT(1) NOT NULL DEFAULT 0 AFTER web_access');
        }
    },
    // Informes que puede ver cada persona en cada negocio. Nadie los recibe de
    // entrada: los administradores siempre ven todos.
    '005_permiso_informes' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('memberships', 'reports')) {
            $pdo->exec("ALTER TABLE memberships ADD COLUMN reports VARCHAR(500) NOT NULL DEFAULT '' AFTER can_void");
        }
    },
    // Roles por negocio con sus permisos. Cada negocio recibe "Administrador"
    // (todos los permisos, fijo) y "Vendedor". Los administradores pasan a
    // Administrador; los miembros se agrupan según sus permisos de antes
    // (acceso web, anular, informes) y cada combinación distinta recibe su rol
    // ("Vendedor" si coincide, si no "Miembro", "Miembro 2"...). Así nadie gana
    // ni pierde acceso. Después se eliminan las columnas antiguas.
    '006_roles' => function () use ($pdo, $columnExists): void {
        $pdo->exec('CREATE TABLE IF NOT EXISTS roles (
            id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            business_id  INT UNSIGNED NOT NULL,
            name         VARCHAR(60) NOT NULL,
            is_admin     TINYINT(1) NOT NULL DEFAULT 0,
            permissions  VARCHAR(2000) NOT NULL DEFAULT \'\',
            created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_roles_name (business_id, name),
            CONSTRAINT fk_roles_business FOREIGN KEY (business_id) REFERENCES businesses(id)
        ) ENGINE=InnoDB');
        if (!$columnExists('memberships', 'role_id')) {
            $pdo->exec('ALTER TABLE memberships ADD COLUMN role_id INT UNSIGNED NULL AFTER business_id');
        }
        foreach (Database::all('SELECT id FROM businesses') as $b) {
            $businessId = (int) $b['id'];
            if (Database::one('SELECT 1 FROM roles WHERE business_id = ?', [$businessId])) {
                continue;
            }
            [$adminId, $sellerId] = App\RoleService::createDefaults($businessId);
            Database::exec("UPDATE memberships SET role_id = ? WHERE business_id = ? AND role = 'admin'", [$adminId, $businessId]);
            // Permisos de cada miembro con el modelo anterior → rol equivalente.
            $byPermissions = [implode(',', App\Permissions::SELLER) => $sellerId];
            $members = Database::all(
                "SELECT user_id, web_access, can_void, reports FROM memberships
                 WHERE business_id = ? AND role_id IS NULL ORDER BY user_id",
                [$businessId],
            );
            foreach ($members as $m) {
                $permissions = App\Permissions::SELLER;
                if ($m['web_access']) {
                    $permissions[] = 'web';
                }
                if ($m['can_void']) {
                    $permissions[] = 'anular';
                }
                foreach (array_filter(explode(',', (string) $m['reports'])) as $report) {
                    $permissions[] = App\Permissions::REPORT_PREFIX . $report;
                }
                $stored = App\Permissions::encode(array_values(array_intersect(App\Permissions::all(), $permissions)));
                if (!isset($byPermissions[$stored])) {
                    $n = count($byPermissions);
                    $name = $n === 1 ? 'Miembro' : 'Miembro ' . $n;
                    Database::exec('INSERT INTO roles (business_id, name, permissions) VALUES (?, ?, ?)',
                        [$businessId, $name, $stored]);
                    $byPermissions[$stored] = (int) $pdo->lastInsertId();
                }
                Database::exec('UPDATE memberships SET role_id = ? WHERE business_id = ? AND user_id = ?',
                    [$byPermissions[$stored], $businessId, $m['user_id']]);
            }
        }
        $pdo->exec('ALTER TABLE memberships MODIFY role_id INT UNSIGNED NOT NULL');
        if (!Database::one("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'memberships' AND CONSTRAINT_NAME = 'fk_memberships_role'")) {
            $pdo->exec('ALTER TABLE memberships ADD KEY ix_memberships_role (role_id),
                        ADD CONSTRAINT fk_memberships_role FOREIGN KEY (role_id) REFERENCES roles(id)');
        }
        foreach (['role', 'web_access', 'can_void', 'reports'] as $old) {
            if ($columnExists('memberships', $old)) {
                $pdo->exec("ALTER TABLE memberships DROP COLUMN $old");
            }
        }
    },
    // Inventario y compras: artículos con stock y costo, compras que suman
    // stock, y el factor global del precio de venta en el emisor.
    '007_inventario' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('issuer', 'sale_factor')) {
            $pdo->exec("ALTER TABLE issuer ADD COLUMN sale_factor DECIMAL(8,4) NOT NULL DEFAULT 1.3000 AFTER currency,
                        ADD COLUMN next_purchase_number INT UNSIGNED NOT NULL DEFAULT 1 AFTER sale_factor");
        }
        // Mismas tablas que en schema.sql.
        $schema = (string) file_get_contents(__DIR__ . '/schema.sql');
        foreach (['products', 'purchases', 'purchase_items'] as $table) {
            if (!preg_match("/CREATE TABLE IF NOT EXISTS $table \(.*?\) ENGINE=InnoDB;/s", $schema, $m)) {
                throw new RuntimeException("No se encontró la tabla $table en schema.sql");
            }
            $pdo->exec($m[0]);
        }
    },
    // Suscripciones: precios, ofertas por temporada, pagos por llave con
    // comprobante. Los negocios que ya existen no se bloquean: los del
    // superadministrador quedan exentos y el resto con 30 días para pagar.
    '008_suscripciones' => function () use ($pdo): void {
        $schema = (string) file_get_contents(__DIR__ . '/schema.sql');
        foreach (['subscription_settings', 'subscription_offers', 'subscriptions', 'subscription_payments'] as $table) {
            if (!preg_match("/CREATE TABLE IF NOT EXISTS $table \(.*?\) ENGINE=InnoDB;/s", $schema, $m)) {
                throw new RuntimeException("No se encontró la tabla $table en schema.sql");
            }
            $pdo->exec($m[0]);
        }
        $pdo->exec('INSERT IGNORE INTO subscription_settings (id) VALUES (1)');
        $pdo->exec('INSERT IGNORE INTO subscriptions (business_id, exempt, activated_at)
                    SELECT DISTINCT m.business_id, 1, NOW() FROM memberships m
                    JOIN users u ON u.id = m.user_id WHERE u.is_superadmin = 1');
        $pdo->exec('INSERT IGNORE INTO subscriptions (business_id, plan, ends_on, activated_at)
                    SELECT id, \'monthly\', CURDATE() + INTERVAL 30 DAY, NOW() FROM businesses');
    },
    // Descuento especial por negocio (negociación directa), además de la oferta.
    '009_descuento_especial' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('subscriptions', 'special_type')) {
            $pdo->exec("ALTER TABLE subscriptions
                ADD COLUMN special_type ENUM('percent','fixed') NULL AFTER onboarding_pending,
                ADD COLUMN special_value DECIMAL(12,2) NULL AFTER special_type,
                ADD COLUMN special_until DATE NULL AFTER special_value,
                ADD COLUMN special_note VARCHAR(255) NOT NULL DEFAULT '' AFTER special_until");
        }
        if (!$columnExists('subscription_payments', 'special_amount')) {
            $pdo->exec('ALTER TABLE subscription_payments
                ADD COLUMN special_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER offer_name');
        }
    },
    // Descripción de la oferta, que el cliente ve al crear su cuenta y al pagar.
    '010_descripcion_oferta' => function () use ($pdo, $columnExists): void {
        if (!$columnExists('subscription_offers', 'description')) {
            $pdo->exec("ALTER TABLE subscription_offers ADD COLUMN description VARCHAR(300) NOT NULL DEFAULT '' AFTER name");
        }
    },
];

$applied = array_column(Database::all('SELECT id FROM schema_migrations'), 'id');
$pending = array_diff(array_keys($migrations), $applied);
if ($pending === []) {
    echo "La base de datos ya está al día.\n";
    exit(0);
}
foreach ($pending as $id) {
    echo "Aplicando {$id}... ";
    $migrations[$id]();
    Database::exec('INSERT INTO schema_migrations (id) VALUES (?)', [$id]);
    echo "hecho.\n";
}
echo "Base de datos actualizada.\n";
