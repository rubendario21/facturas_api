-- Esquema de la API de Facturas (MariaDB 10.6+ / MySQL 8+).
-- Uso: mysql -u root -p < database/schema.sql

CREATE DATABASE IF NOT EXISTS facturas
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE facturas;

-- Un negocio agrupa usuarios, emisor, facturas y pagos.
CREATE TABLE IF NOT EXISTS businesses (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL,
  -- Contador de cambios: cada modificación recibe el siguiente valor (rev),
  -- y los dispositivos piden "todo lo que cambió desde mi último rev".
  last_rev    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  -- Un negocio desactivado no puede usarse (nadie entra en él).
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Cuentas de usuario (una por persona). A qué negocios pertenece y con qué
-- rol está en memberships.
CREATE TABLE IF NOT EXISTS users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120) NOT NULL,
  username       VARCHAR(60)  NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  -- Dueño de la plataforma: crea negocios y puede gestionar cualquiera.
  is_superadmin  TINYINT(1) NOT NULL DEFAULT 0,
  -- Negocio que se abre por defecto al iniciar sesión.
  last_business_id INT UNSIGNED NULL,
  active         TINYINT(1) NOT NULL DEFAULT 1,
  -- Se incrementa al cambiar contraseña o desactivar: invalida sesiones.
  token_version  INT UNSIGNED NOT NULL DEFAULT 1,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB;

-- Roles de cada negocio, con sus permisos (ver src/Permissions.php). El rol
-- con is_admin = 1 ("Administrador") tiene siempre todos y no se modifica.
CREATE TABLE IF NOT EXISTS roles (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  business_id  INT UNSIGNED NOT NULL,
  name         VARCHAR(60) NOT NULL,
  is_admin     TINYINT(1) NOT NULL DEFAULT 0,
  -- Permisos separados por comas (facturas,pagos,informe:cartera...).
  permissions  VARCHAR(2000) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_roles_name (business_id, name),
  CONSTRAINT fk_roles_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

-- Pertenencia de un usuario a un negocio, con su rol en él.
CREATE TABLE IF NOT EXISTS memberships (
  user_id      INT UNSIGNED NOT NULL,
  business_id  INT UNSIGNED NOT NULL,
  role_id      INT UNSIGNED NOT NULL,
  active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, business_id),
  KEY ix_memberships_business (business_id),
  KEY ix_memberships_role (role_id),
  CONSTRAINT fk_memberships_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_memberships_business FOREIGN KEY (business_id) REFERENCES businesses(id),
  CONSTRAINT fk_memberships_role FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS issuer (
  business_id          INT UNSIGNED PRIMARY KEY,
  name                 VARCHAR(150) NOT NULL DEFAULT '',
  tax_id               VARCHAR(60)  NOT NULL DEFAULT '',
  address              VARCHAR(255) NOT NULL DEFAULT '',
  city                 VARCHAR(120) NOT NULL DEFAULT '',
  phone                VARCHAR(60)  NOT NULL DEFAULT '',
  email                VARCHAR(120) NOT NULL DEFAULT '',
  bank_account         VARCHAR(120) NOT NULL DEFAULT '',
  invoice_prefix       VARCHAR(20)  NOT NULL DEFAULT 'F-',
  next_invoice_number  INT UNSIGNED NOT NULL DEFAULT 1,
  next_receipt_number  INT UNSIGNED NOT NULL DEFAULT 1,
  default_tax_rate     DECIMAL(5,2) NOT NULL DEFAULT 19.00,
  currency             VARCHAR(10)  NOT NULL DEFAULT '$',
  -- Precio de venta = costo de la última compra × factor (el del artículo o este).
  sale_factor          DECIMAL(8,4) NOT NULL DEFAULT 1.3000,
  next_purchase_number INT UNSIGNED NOT NULL DEFAULT 1,
  logo                 MEDIUMBLOB NULL,
  rev                  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_issuer_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

-- Los ids de facturas y pagos son UUID generados en el dispositivo, para
-- poder crearlos sin conexión. El número (F-0001 / RC-0001) lo asigna el
-- servidor al sincronizar.
CREATE TABLE IF NOT EXISTS invoices (
  id              CHAR(36) PRIMARY KEY,
  business_id     INT UNSIGNED NOT NULL,
  number          VARCHAR(40) NULL,
  issue_date      DATE NOT NULL,
  due_date        DATE NULL,
  client_name     VARCHAR(150) NOT NULL,
  client_tax_id   VARCHAR(60)  NOT NULL DEFAULT '',
  client_address  VARCHAR(255) NOT NULL DEFAULT '',
  client_email    VARCHAR(120) NOT NULL DEFAULT '',
  tax_rate        DECIMAL(5,2) NOT NULL,
  notes           TEXT NULL,
  -- Conceptos: [{"description":..,"quantity":..,"unit_price":.., "product_id"?:..}, ...]
  -- Con product_id, el concepto es un artículo del inventario y descuenta stock.
  items           LONGTEXT NOT NULL,
  paid            TINYINT(1) NOT NULL DEFAULT 0,
  paid_date       DATE NULL,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at      DATETIME NULL,
  -- Anulada: sigue en el historial, con el motivo y quién la anuló.
  voided_at       DATETIME NULL,
  void_reason     VARCHAR(255) NULL,
  voided_by       INT UNSIGNED NULL,
  rev             BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_invoices_number (business_id, number),
  KEY ix_invoices_rev (business_id, rev),
  CONSTRAINT fk_invoices_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
  id              CHAR(36) PRIMARY KEY,
  business_id     INT UNSIGNED NOT NULL,
  invoice_id      CHAR(36) NOT NULL,
  receipt_number  VARCHAR(40) NULL,
  amount          DECIMAL(14,2) NOT NULL,
  date            DATE NOT NULL,
  method          VARCHAR(40)  NOT NULL DEFAULT '',
  note            VARCHAR(255) NOT NULL DEFAULT '',
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at      DATETIME NULL,
  -- Anulada: sigue en el historial, con el motivo y quién la anuló.
  voided_at       DATETIME NULL,
  void_reason     VARCHAR(255) NULL,
  voided_by       INT UNSIGNED NULL,
  rev             BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_payments_receipt (business_id, receipt_number),
  KEY ix_payments_rev (business_id, rev),
  KEY ix_payments_invoice (invoice_id),
  CONSTRAINT fk_payments_business FOREIGN KEY (business_id) REFERENCES businesses(id),
  CONSTRAINT fk_payments_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id)
) ENGINE=InnoDB;

-- Artículos del inventario. El id es un UUID del dispositivo (se pueden crear
-- sin conexión). stock y last_cost los mantiene el servidor: las compras
-- suman, las facturas restan y las anulaciones lo devuelven.
CREATE TABLE IF NOT EXISTS products (
  id          CHAR(36) PRIMARY KEY,
  business_id INT UNSIGNED NOT NULL,
  code        VARCHAR(20)  NOT NULL,
  name        VARCHAR(150) NOT NULL,
  unit        VARCHAR(20)  NOT NULL DEFAULT 'UND',
  -- Factor propio para el precio de venta; NULL = el factor global del emisor.
  factor      DECIMAL(8,4) NULL,
  -- Costo unitario de la última compra vigente.
  last_cost   DECIMAL(14,2) NOT NULL DEFAULT 0,
  stock       DECIMAL(14,3) NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  rev         BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_products_code (business_id, code),
  KEY ix_products_rev (business_id, rev),
  CONSTRAINT fk_products_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

-- Compras a proveedores: suman stock y fijan el costo de sus artículos. No se
-- editan; si hay un error se anulan (con motivo) y se registra otra.
CREATE TABLE IF NOT EXISTS purchases (
  id           CHAR(36) PRIMARY KEY,
  business_id  INT UNSIGNED NOT NULL,
  number       VARCHAR(40) NULL,
  date         DATE NOT NULL,
  supplier     VARCHAR(150) NOT NULL DEFAULT '',
  document     VARCHAR(60)  NOT NULL DEFAULT '',
  notes        TEXT NULL,
  created_by   INT UNSIGNED NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  voided_at    DATETIME NULL,
  void_reason  VARCHAR(255) NULL,
  voided_by    INT UNSIGNED NULL,
  rev          BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_purchases_number (business_id, number),
  KEY ix_purchases_rev (business_id, rev),
  CONSTRAINT fk_purchases_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS purchase_items (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id  CHAR(36) NOT NULL,
  product_id   CHAR(36) NOT NULL,
  quantity     DECIMAL(14,3) NOT NULL,
  unit_cost    DECIMAL(14,2) NOT NULL,
  position     SMALLINT UNSIGNED NOT NULL,
  KEY ix_purchase_items_product (product_id),
  CONSTRAINT fk_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id),
  CONSTRAINT fk_purchase_items_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- Intentos fallidos de login, para frenar ataques de fuerza bruta.
CREATE TABLE IF NOT EXISTS login_attempts (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip          VARCHAR(45) NOT NULL,
  username    VARCHAR(60) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_attempts (ip, username, created_at)
) ENGINE=InnoDB;

-- Suscripciones de la plataforma (ver App\Domain\SubscriptionService).
-- Configuración única: precios, días de gracia y datos para pagar por llave.
CREATE TABLE IF NOT EXISTS subscription_settings (
  id              TINYINT UNSIGNED PRIMARY KEY,
  monthly_price   DECIMAL(12,2) NOT NULL DEFAULT 0,
  annual_price    DECIMAL(12,2) NOT NULL DEFAULT 0,
  grace_days      SMALLINT UNSIGNED NOT NULL DEFAULT 3,
  warn_days       SMALLINT UNSIGNED NOT NULL DEFAULT 7,
  payment_key     VARCHAR(120) NOT NULL DEFAULT '',
  payment_holder  VARCHAR(150) NOT NULL DEFAULT '',
  qr_path         VARCHAR(255) NULL,
  qr_mime         VARCHAR(60) NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT IGNORE INTO subscription_settings (id) VALUES (1);

-- Ofertas por temporada: descuento sobre el próximo pago de los negocios.
CREATE TABLE IF NOT EXISTS subscription_offers (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(120) NOT NULL,
  -- Texto opcional para explicarle la oferta al cliente.
  description     VARCHAR(300) NOT NULL DEFAULT '',
  discount_type   ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
  discount_value  DECIMAL(12,2) NOT NULL,
  applies_to      ENUM('all','new','existing') NOT NULL DEFAULT 'all',
  plan            ENUM('both','monthly','annual') NOT NULL DEFAULT 'both',
  starts_on       DATE NOT NULL,
  ends_on         DATE NOT NULL,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Suscripción de cada negocio. Sin fila (o sin ends_on) = cliente nuevo sin activar.
CREATE TABLE IF NOT EXISTS subscriptions (
  business_id         INT UNSIGNED PRIMARY KEY,
  plan                ENUM('monthly','annual') NULL,
  ends_on             DATE NULL,
  exempt              TINYINT(1) NOT NULL DEFAULT 0,
  activated_at        DATETIME NULL,
  -- Recién activado: su administrador debe completar los datos del negocio.
  onboarding_pending  TINYINT(1) NOT NULL DEFAULT 0,
  -- Descuento especial negociado con este negocio. Se suma al de la oferta
  -- vigente (se aplica sobre lo que queda). Sin fecha: no vence.
  special_type        ENUM('percent','fixed') NULL,
  special_value       DECIMAL(12,2) NULL,
  special_until       DATE NULL,
  special_note        VARCHAR(255) NOT NULL DEFAULT '',
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_subscriptions_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

-- Pagos de suscripción por llave, con comprobante obligatorio y lectura del valor.
CREATE TABLE IF NOT EXISTS subscription_payments (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  business_id      INT UNSIGNED NOT NULL,
  plan             ENUM('monthly','annual') NOT NULL,
  base_amount      DECIMAL(12,2) NOT NULL,
  discount_amount  DECIMAL(12,2) NOT NULL DEFAULT 0,
  amount_due       DECIMAL(12,2) NOT NULL,
  offer_id         INT UNSIGNED NULL,
  offer_name       VARCHAR(120) NULL,
  -- Parte de discount_amount que viene del descuento especial del negocio.
  special_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  is_new_client    TINYINT(1) NOT NULL DEFAULT 0,
  proof_path       VARCHAR(255) NOT NULL,
  proof_mime       VARCHAR(60) NOT NULL,
  -- Lectura automática del comprobante: match | mismatch | unreadable | error.
  read_status      VARCHAR(20) NOT NULL,
  read_amount      DECIMAL(12,2) NULL,
  read_detail      VARCHAR(500) NOT NULL DEFAULT '',
  status           ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  submitted_by     INT UNSIGNED NOT NULL,
  submitted_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_by     INT UNSIGNED NULL,
  processed_at     DATETIME NULL,
  process_note     VARCHAR(255) NOT NULL DEFAULT '',
  period_start     DATE NULL,
  period_end       DATE NULL,
  KEY ix_subpay_business (business_id, submitted_at),
  KEY ix_subpay_status (status, submitted_at),
  CONSTRAINT fk_subpay_business FOREIGN KEY (business_id) REFERENCES businesses(id)
) ENGINE=InnoDB;

-- Migraciones aplicadas (ver database/migrate.php). Una instalación nueva ya
-- incluye todas.
CREATE TABLE IF NOT EXISTS schema_migrations (
  id          VARCHAR(80) PRIMARY KEY,
  applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT IGNORE INTO schema_migrations (id) VALUES ('002_multi_negocio'), ('003_anulaciones'), ('004_permiso_anular'), ('005_permiso_informes'), ('006_roles'), ('007_inventario'), ('008_suscripciones'), ('009_descuento_especial'), ('010_descripcion_oferta');
