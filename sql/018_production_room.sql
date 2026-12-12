-- Aleltu eIFMS 018: Production Room (Dairy Processing) -- additive migration.
-- Renumbered from 014_production_room.sql so numeric order is unambiguous:
-- run after 014_fix_audit, 015, 016 and 017_finance_controls.  It does not modify historic stock.

CREATE TABLE IF NOT EXISTS pr_locations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(30) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    warehouse_id INT NOT NULL UNIQUE,
    location_type ENUM('production','quarantine') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (warehouse_id) REFERENCES wh_warehouses(id)
) ENGINE=InnoDB;

INSERT INTO wh_warehouses (name, product_class, location, requires_cold_storage)
SELECT 'Production Room - Dairy Processing', 'general', 'Dairy Processing Department', 1
WHERE NOT EXISTS (SELECT 1 FROM wh_warehouses WHERE name = 'Production Room - Dairy Processing');

INSERT INTO wh_warehouses (name, product_class, location, requires_cold_storage)
SELECT 'Production Room - Quarantine', 'milk', 'Dairy Processing Department - QC Hold', 1
WHERE NOT EXISTS (SELECT 1 FROM wh_warehouses WHERE name = 'Production Room - Quarantine');

INSERT INTO pr_locations (code, name, warehouse_id, location_type)
SELECT 'PRODUCTION_ROOM', 'Production Room - Dairy Processing', w.id, 'production'
FROM wh_warehouses w WHERE w.name = 'Production Room - Dairy Processing'
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO pr_locations (code, name, warehouse_id, location_type)
SELECT 'PRODUCTION_QUARANTINE', 'Production Room - Quarantine', w.id, 'quarantine'
FROM wh_warehouses w WHERE w.name = 'Production Room - Quarantine'
ON DUPLICATE KEY UPDATE name = VALUES(name);

CREATE TABLE IF NOT EXISTS dairy_milk_transfers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    milking_session_id INT NOT NULL,
    warehouse_id INT NOT NULL,
    stock_item_id INT NOT NULL,
    quantity_liters DECIMAL(12,2) NOT NULL,
    stock_batch_id INT NOT NULL,
    transferred_by INT NOT NULL,
    transferred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dairy_milk_transfer_session (milking_session_id),
    FOREIGN KEY (milking_session_id) REFERENCES dairy_milking_sessions(id),
    FOREIGN KEY (warehouse_id) REFERENCES wh_warehouses(id),
    FOREIGN KEY (stock_item_id) REFERENCES wh_stock_items(id),
    FOREIGN KEY (stock_batch_id) REFERENCES wh_stock_batches(id),
    FOREIGN KEY (transferred_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pr_milk_receivings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    receiving_number VARCHAR(50) NOT NULL UNIQUE,
    receiving_at DATETIME NOT NULL,
    source_type ENUM('farm_transfer','external_supplier','shop_buyback') NOT NULL,
    source_reference VARCHAR(120) NULL,
    supplier_name VARCHAR(150) NULL,
    shop_id INT NULL,
    original_dispatch_id INT NULL,
    original_dispatch_reference VARCHAR(100) NULL,
    claimed_quantity_liters DECIMAL(12,2) NULL,
    physical_quantity_liters DECIMAL(12,2) NOT NULL,
    accepted_quantity_liters DECIMAL(12,2) NOT NULL DEFAULT 0,
    rejected_quantity_liters DECIMAL(12,2) NOT NULL DEFAULT 0,
    quarantined_quantity_liters DECIMAL(12,2) NOT NULL DEFAULT 0,
    qc_status ENUM('pending','approved','rejected','quarantined') NOT NULL DEFAULT 'pending',
    quality_notes TEXT NULL,
    rejection_reason TEXT NULL,
    quarantine_reason TEXT NULL,
    lot_number VARCHAR(100) NULL,
    expiry_date DATE NULL,
    unit_cost DECIMAL(14,4) NOT NULL DEFAULT 0,
    purchase_order_id INT NULL,
    settlement_reference VARCHAR(100) NULL,
    settlement_method ENUM('receivable_offset','cash_bank') NULL,
    accounting_status ENUM('not_required','pending_decision','approved_for_posting') NOT NULL DEFAULT 'not_required',
    production_warehouse_id INT NOT NULL,
    quarantine_warehouse_id INT NOT NULL,
    accepted_stock_batch_id INT NULL,
    quarantine_stock_batch_id INT NULL,
    received_by INT NOT NULL,
    verified_by INT NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (shop_id) REFERENCES dist_shops(id) ON DELETE SET NULL,
    FOREIGN KEY (original_dispatch_id) REFERENCES dist_dispatches(id) ON DELETE SET NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES fin_purchase_orders(id) ON DELETE SET NULL,
    FOREIGN KEY (production_warehouse_id) REFERENCES wh_warehouses(id),
    FOREIGN KEY (quarantine_warehouse_id) REFERENCES wh_warehouses(id),
    FOREIGN KEY (accepted_stock_batch_id) REFERENCES wh_stock_batches(id),
    FOREIGN KEY (quarantine_stock_batch_id) REFERENCES wh_stock_batches(id),
    FOREIGN KEY (received_by) REFERENCES users(id),
    FOREIGN KEY (verified_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    INDEX idx_pr_milk_receiving_date (receiving_at, source_type),
    INDEX idx_pr_milk_receiving_qc (qc_status)
) ENGINE=InnoDB;

ALTER TABLE pr_milk_receivings ADD COLUMN IF NOT EXISTS settlement_method ENUM('receivable_offset','cash_bank') NULL AFTER settlement_reference;

CREATE TABLE IF NOT EXISTS pr_container_sizes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    volume_ml DECIMAL(10,2) NOT NULL,
    cup_stock_item_id INT NULL,
    lid_stock_item_id INT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_pr_container_name (name),
    FOREIGN KEY (cup_stock_item_id) REFERENCES wh_stock_items(id) ON DELETE SET NULL,
    FOREIGN KEY (lid_stock_item_id) REFERENCES wh_stock_items(id) ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO pr_container_sizes (name, volume_ml)
SELECT '250 ml cup', 250 WHERE NOT EXISTS (SELECT 1 FROM pr_container_sizes WHERE name = '250 ml cup');
INSERT INTO pr_container_sizes (name, volume_ml)
SELECT '400 ml cup', 400 WHERE NOT EXISTS (SELECT 1 FROM pr_container_sizes WHERE name = '400 ml cup');
INSERT INTO pr_container_sizes (name, volume_ml)
SELECT '500 ml cup', 500 WHERE NOT EXISTS (SELECT 1 FROM pr_container_sizes WHERE name = '500 ml cup');

CREATE TABLE IF NOT EXISTS pr_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_number VARCHAR(60) NOT NULL UNIQUE,
    production_warehouse_id INT NOT NULL,
    production_started_at DATETIME NOT NULL,
    production_completed_at DATETIME NULL,
    storage_notes TEXT NULL,
    quality_notes TEXT NULL,
    status ENUM('draft','verified','approved','voided') NOT NULL DEFAULT 'draft',
    created_by INT NOT NULL,
    edited_by INT NULL,
    verified_by INT NULL,
    verified_at DATETIME NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    locked_at DATETIME NULL,
    total_input_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    total_output_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (production_warehouse_id) REFERENCES wh_warehouses(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (edited_by) REFERENCES users(id),
    FOREIGN KEY (verified_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    INDEX idx_pr_batch_status_date (status, production_started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pr_batch_inputs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    stock_item_id INT NOT NULL,
    quantity DECIMAL(12,2) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    input_type ENUM('raw_milk','ingredient','packaging') NOT NULL,
    issued_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    FOREIGN KEY (batch_id) REFERENCES pr_batches(id) ON DELETE CASCADE,
    FOREIGN KEY (stock_item_id) REFERENCES wh_stock_items(id),
    INDEX idx_pr_batch_input (batch_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pr_batch_outputs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    stock_item_id INT NOT NULL,
    product_type VARCHAR(100) NOT NULL,
    quantity DECIMAL(12,2) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    expiry_date DATE NULL,
    storage_location VARCHAR(150) NULL,
    allocation_percent DECIMAL(7,4) NOT NULL DEFAULT 0,
    output_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
    stock_batch_id INT NULL,
    FOREIGN KEY (batch_id) REFERENCES pr_batches(id) ON DELETE CASCADE,
    FOREIGN KEY (stock_item_id) REFERENCES wh_stock_items(id),
    FOREIGN KEY (stock_batch_id) REFERENCES wh_stock_batches(id),
    INDEX idx_pr_batch_output (batch_id)
) ENGINE=InnoDB;

ALTER TABLE pr_batch_outputs ADD COLUMN IF NOT EXISTS allocation_percent DECIMAL(7,4) NOT NULL DEFAULT 0 AFTER storage_location;

CREATE TABLE IF NOT EXISTS pr_batch_container_counts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_output_id INT NOT NULL,
    container_size_id INT NOT NULL,
    cup_count INT NOT NULL,
    total_volume_liters DECIMAL(12,3) NOT NULL,
    FOREIGN KEY (batch_output_id) REFERENCES pr_batch_outputs(id) ON DELETE CASCADE,
    FOREIGN KEY (container_size_id) REFERENCES pr_container_sizes(id),
    UNIQUE KEY uq_pr_output_container (batch_output_id, container_size_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pr_batch_waste_byproducts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    entry_type ENUM('waste','loss','byproduct') NOT NULL,
    description VARCHAR(150) NOT NULL,
    stock_item_id INT NULL,
    quantity DECIMAL(12,2) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    stock_batch_id INT NULL,
    notes TEXT NULL,
    FOREIGN KEY (batch_id) REFERENCES pr_batches(id) ON DELETE CASCADE,
    FOREIGN KEY (stock_item_id) REFERENCES wh_stock_items(id) ON DELETE SET NULL,
    FOREIGN KEY (stock_batch_id) REFERENCES wh_stock_batches(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pr_audit_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(40) NOT NULL,
    entity_id INT NOT NULL,
    event_type VARCHAR(50) NOT NULL,
    details TEXT NULL,
    performed_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (performed_by) REFERENCES users(id),
    INDEX idx_pr_audit_entity (entity_type, entity_id, created_at)
) ENGINE=InnoDB;

INSERT INTO roles (name, description) SELECT 'production_operator', 'Dairy Processing: create receiving and draft batches' WHERE NOT EXISTS (SELECT 1 FROM roles WHERE name='production_operator');
INSERT INTO roles (name, description) SELECT 'production_verifier', 'Dairy Processing: independently verify receiving and batches' WHERE NOT EXISTS (SELECT 1 FROM roles WHERE name='production_verifier');
INSERT INTO roles (name, description) SELECT 'production_manager', 'Dairy Processing: approve and close production batches' WHERE NOT EXISTS (SELECT 1 FROM roles WHERE name='production_manager');
INSERT INTO permissions (module, action_code, description)
SELECT 'production','view','View production receiving and batches' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE module='production' AND action_code='view');
INSERT INTO permissions (module, action_code, description)
SELECT 'production','create','Create production receiving and draft batches' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE module='production' AND action_code='create');
INSERT INTO permissions (module, action_code, description)
SELECT 'production','verify','Verify production receiving and batches' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE module='production' AND action_code='verify');
INSERT INTO permissions (module, action_code, description)
SELECT 'production','approve','Approve and post production batches' WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE module='production' AND action_code='approve');
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id,p.id FROM roles r JOIN permissions p ON p.module='production' AND p.action_code IN ('view','create') WHERE r.name='production_operator' AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id=r.id AND x.permission_id=p.id);
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id,p.id FROM roles r JOIN permissions p ON p.module='production' AND p.action_code IN ('view','verify') WHERE r.name='production_verifier' AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id=r.id AND x.permission_id=p.id);
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id,p.id FROM roles r JOIN permissions p ON p.module='production' AND p.action_code IN ('view','approve') WHERE r.name='production_manager' AND NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id=r.id AND x.permission_id=p.id);
