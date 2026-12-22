-- IMS live database, version 1. For MariaDB 10.4+ or MySQL 8.0.16+ (older versions ignore CHECK rules).
-- Creates empty tables only. Nothing here changes the local SQLite database.
-- Times are UTC: the app must run SET time_zone = '+00:00' on every connection.
-- Amounts are Philippine pesos. Names compare without regard to capital letters.
-- is_live is 1 for a normal row and NULL for a deleted one, so an ID can be used again after deletion.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE schema_migrations (
  version VARCHAR(100) NOT NULL,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT pk_schema_migrations PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Which numbered files have been run';

-- People who can sign in

CREATE TABLE accounts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(50) NOT NULL,
  display_name VARCHAR(100) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL DEFAULT 'support',
  is_active BOOLEAN NOT NULL DEFAULT 0,
  session_version INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Raised to sign the person out everywhere',
  reset_requested_at DATETIME NULL COMMENT 'Set while a password reset is waiting',
  disabled_at DATETIME NULL COMMENT 'NULL and not active means the request is still waiting for approval',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_accounts PRIMARY KEY (id),
  CONSTRAINT uq_accounts_username UNIQUE (username),
  CONSTRAINT ck_accounts_role CHECK (role IN ('superadmin','admin','support'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_failures (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(255) NOT NULL COMMENT 'As typed, so it may not be a real account',
  ip_address VARCHAR(45) NOT NULL,
  failed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT pk_login_failures PRIMARY KEY (id),
  INDEX idx_login_failures_ip (ip_address, failed_at),
  INDEX idx_login_failures_failed_at (failed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Kept for 15 minutes to slow down password guessing';

CREATE TABLE audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  account_id BIGINT UNSIGNED NULL COMMENT 'NULL when nobody was signed in',
  actor_name VARCHAR(160) NOT NULL COMMENT 'Name at the time, kept even if the account is renamed',
  action VARCHAR(100) NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  ip_address VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT pk_audit_log PRIMARY KEY (id),
  CONSTRAINT fk_audit_log_account_id FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  INDEX idx_audit_log_account_id (account_id),
  INDEX idx_audit_log_ip (ip_address, created_at),
  INDEX idx_audit_log_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Sign-ins, account changes and exports. Kept for one year';

-- Shared lists

CREATE TABLE sites (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT 1 COMMENT '0 hides it from new entries',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_sites PRIMARY KEY (id),
  CONSTRAINT uq_sites_name UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE departments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_departments PRIMARY KEY (id),
  CONSTRAINT uq_departments_name UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_categories PRIMARY KEY (id),
  CONSTRAINT uq_categories_name UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Used by assets and supplies';

CREATE TABLE suppliers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_suppliers PRIMARY KEY (id),
  CONSTRAINT uq_suppliers_name UNIQUE (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Companies: asset and supply suppliers, and license providers';

CREATE TABLE employees (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_code VARCHAR(50) NULL COMMENT 'Company ID number, optional. Tells apart two people with the same name',
  full_name VARCHAR(200) NOT NULL,
  is_active BOOLEAN NOT NULL DEFAULT 1 COMMENT '0 when the person has left',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_employees PRIMARY KEY (id),
  CONSTRAINT uq_employees_employee_code UNIQUE (employee_code),
  INDEX idx_employees_full_name (full_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='People who hold assets. Separate from accounts, which are people who sign in';

-- Registers

CREATE TABLE assets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_code VARCHAR(200) NOT NULL COMMENT 'Shown as Asset ID',
  serial_number VARCHAR(200) NULL,
  name VARCHAR(200) NOT NULL,
  category_id BIGINT UNSIGNED NULL,
  brand VARCHAR(200) NULL,
  model VARCHAR(200) NULL,
  specifications VARCHAR(2000) NULL,
  employee_id BIGINT UNSIGNED NULL COMMENT 'Who has it now. Earlier holders are in events',
  department_id BIGINT UNSIGNED NULL,
  site_id BIGINT UNSIGNED NULL,
  room VARCHAR(200) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'In storage',
  item_condition VARCHAR(200) NULL,
  purchase_cost DECIMAL(19,4) NULL,
  supplier_id BIGINT UNSIGNED NULL,
  invoice_number VARCHAR(200) NULL,
  warranty_expires_on DATE NULL,
  notes VARCHAR(2000) NULL,
  row_version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Raised on every save, to catch two people editing at once',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  is_live TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) VIRTUAL,
  CONSTRAINT pk_assets PRIMARY KEY (id),
  CONSTRAINT uq_assets_asset_code UNIQUE (asset_code, is_live),
  CONSTRAINT fk_assets_category_id FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  CONSTRAINT fk_assets_employee_id FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT,
  CONSTRAINT fk_assets_department_id FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT,
  CONSTRAINT fk_assets_site_id FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE RESTRICT,
  CONSTRAINT fk_assets_supplier_id FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE RESTRICT,
  CONSTRAINT ck_assets_status CHECK (status IN ('In storage','In use','Under repair','Retired','Lost')),
  CONSTRAINT ck_assets_purchase_cost CHECK (purchase_cost >= 0),
  INDEX idx_assets_category_id (category_id),
  INDEX idx_assets_employee_id (employee_id),
  INDEX idx_assets_department_id (department_id),
  INDEX idx_assets_site_id (site_id),
  INDEX idx_assets_supplier_id (supplier_id),
  INDEX idx_assets_warranty (warranty_expires_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE supply_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sku VARCHAR(200) NOT NULL,
  name VARCHAR(200) NOT NULL,
  category_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT pk_supply_items PRIMARY KEY (id),
  CONSTRAINT uq_supply_items_sku UNIQUE (sku),
  CONSTRAINT fk_supply_items_category_id FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE RESTRICT,
  INDEX idx_supply_items_category_id (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='What the item is. One row per SKU';

CREATE TABLE supply_stocks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  supply_item_id BIGINT UNSIGNED NOT NULL,
  site_id BIGINT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Changed only together with a row in events',
  reorder_level INT UNSIGNED NULL COMMENT 'NULL means no low-stock alert',
  supplier_id BIGINT UNSIGNED NULL,
  unit_cost DECIMAL(19,4) NULL,
  notes VARCHAR(2000) NULL,
  row_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  is_live TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) VIRTUAL,
  CONSTRAINT pk_supply_stocks PRIMARY KEY (id),
  CONSTRAINT uq_supply_stocks_item_site UNIQUE (supply_item_id, site_id, is_live),
  CONSTRAINT fk_supply_stocks_supply_item_id FOREIGN KEY (supply_item_id) REFERENCES supply_items (id) ON DELETE RESTRICT,
  CONSTRAINT fk_supply_stocks_site_id FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE RESTRICT,
  CONSTRAINT fk_supply_stocks_supplier_id FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE RESTRICT,
  CONSTRAINT ck_supply_stocks_unit_cost CHECK (unit_cost >= 0),
  INDEX idx_supply_stocks_site_id (site_id),
  INDEX idx_supply_stocks_supplier_id (supplier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='How many of an item are at one site. One row in the Supplies list';

CREATE TABLE licenses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(200) NOT NULL,
  provider_id BIGINT UNSIGNED NOT NULL,
  site_id BIGINT UNSIGNED NULL,
  seats_total INT UNSIGNED NULL COMMENT 'NULL when not known',
  seats_assigned INT UNSIGNED NOT NULL DEFAULT 0,
  assignment_notes VARCHAR(2000) NULL,
  cost DECIMAL(19,4) NULL COMMENT 'Per billing period',
  billing_frequency VARCHAR(200) NULL,
  renews_on DATE NULL,
  expires_on DATE NULL,
  document_reference VARCHAR(200) NULL,
  notes VARCHAR(2000) NULL,
  row_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  CONSTRAINT pk_licenses PRIMARY KEY (id),
  CONSTRAINT fk_licenses_provider_id FOREIGN KEY (provider_id) REFERENCES suppliers (id) ON DELETE RESTRICT,
  CONSTRAINT fk_licenses_site_id FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE RESTRICT,
  CONSTRAINT ck_licenses_seats CHECK (seats_total IS NULL OR seats_assigned <= seats_total),
  CONSTRAINT ck_licenses_cost CHECK (cost >= 0),
  INDEX idx_licenses_provider_id (provider_id),
  INDEX idx_licenses_site_id (site_id),
  INDEX idx_licenses_renews_on (renews_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History

CREATE TABLE events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  asset_id BIGINT UNSIGNED NULL,
  supply_stock_id BIGINT UNSIGNED NULL,
  license_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(20) NOT NULL,
  detail TEXT NOT NULL COMMENT 'Text, because a long edit lists every changed field',
  employee_id BIGINT UNSIGNED NULL COMMENT 'Assets only: who had it after this event',
  site_id BIGINT UNSIGNED NULL COMMENT 'Assets only: where it was after this event',
  asset_status VARCHAR(20) NULL COMMENT 'Assets only: its status after this event',
  quantity_before INT UNSIGNED NULL COMMENT 'Supplies only',
  quantity_after INT UNSIGNED NULL COMMENT 'Supplies only',
  account_id BIGINT UNSIGNED NULL COMMENT 'NULL for old entries made before accounts were recorded',
  actor_name VARCHAR(160) NOT NULL COMMENT 'Name at the time',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT pk_events PRIMARY KEY (id),
  CONSTRAINT fk_events_asset_id FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE RESTRICT,
  CONSTRAINT fk_events_supply_stock_id FOREIGN KEY (supply_stock_id) REFERENCES supply_stocks (id) ON DELETE RESTRICT,
  CONSTRAINT fk_events_license_id FOREIGN KEY (license_id) REFERENCES licenses (id) ON DELETE RESTRICT,
  CONSTRAINT fk_events_employee_id FOREIGN KEY (employee_id) REFERENCES employees (id) ON DELETE RESTRICT,
  CONSTRAINT fk_events_site_id FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE RESTRICT,
  CONSTRAINT fk_events_account_id FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
  CONSTRAINT ck_events_one_record CHECK ((asset_id IS NOT NULL) + (supply_stock_id IS NOT NULL) + (license_id IS NOT NULL) = 1),
  CONSTRAINT ck_events_type CHECK (event_type IN ('Record','Deleted','Restored','Assignment','Return','Transfer','Repair','Audit','Receive','Issue','Adjustment','Renewal','Note')),
  CONSTRAINT ck_events_asset_only CHECK (asset_id IS NOT NULL OR (employee_id IS NULL AND site_id IS NULL AND asset_status IS NULL)),
  CONSTRAINT ck_events_quantity CHECK ((event_type IN ('Receive','Issue','Adjustment')) = (quantity_after IS NOT NULL) AND (quantity_before IS NULL) = (quantity_after IS NULL) AND (quantity_after IS NULL OR supply_stock_id IS NOT NULL)),
  INDEX idx_events_asset (asset_id, event_type, created_at),
  INDEX idx_events_supply_stock (supply_stock_id, created_at),
  INDEX idx_events_license (license_id, created_at),
  INDEX idx_events_created_at (created_at),
  INDEX idx_events_employee_id (employee_id),
  INDEX idx_events_site_id (site_id),
  INDEX idx_events_account_id (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Every change to an asset, supply or license. Kept as long as the record';

INSERT INTO schema_migrations (version) VALUES ('001_initial_schema');
