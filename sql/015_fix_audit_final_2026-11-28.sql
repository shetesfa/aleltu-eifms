-- ============================================================================
-- Aleltu Farm EIFMS — Migration 015: final audit parity fix (2026-11-28)
--
-- Brings ANY database built from sql/schema.sql up to full parity with the
-- code: every column/table the PHP code references that no earlier sql/ file
-- creates. Safe to run more than once (every statement is IF NOT EXISTS /
-- guarded). Run AFTER schema.sql and the other migrations, in phpMyAdmin.
-- It NEVER deletes, truncates or rewrites existing rows; it only ADDS
-- missing tables/columns (all new columns are NULLable or have a DEFAULT,
-- so existing rows are untouched).
--
-- Fixes the white/blank finance dashboard (and the other blank pages):
--   fin_transactions.payment_method, fin_expenses.bank_account_id,
--   fin_expenses.withdrawal_type, dist_dispatches.shop_id,
--   wh_minimum_stock_rules.daily_burn_override,
--   fin_purchase_orders.material_request_id, ...
-- ============================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. Tables the code uses that sql/schema.sql never creates
--    (definitions are the live database's own, or sql/014's where the live
--    dump predates the table). CREATE IF NOT EXISTS: no-op if already there.
-- ---------------------------------------------------------------------------
-- dist_shops (from live dump)
CREATE TABLE IF NOT EXISTS `dist_shops` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shop_name` varchar(150) NOT NULL,
  `manager_name` varchar(150) NOT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `address` varchar(200) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- emp_status_logs (from live dump)
CREATE TABLE IF NOT EXISTS `emp_status_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `employee_id` int(11) NOT NULL,
  `old_status` varchar(50) NOT NULL,
  `new_status` varchar(50) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `changed_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `changed_by` (`changed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dept_material_requests (from live dump)
CREATE TABLE IF NOT EXISTS `dept_material_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `department_id` int(11) NOT NULL,
  `stock_item_id` int(11) NOT NULL,
  `custom_item_name` varchar(150) DEFAULT NULL,
  `requested_quantity` decimal(12,2) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `issued_quantity` decimal(12,2) NOT NULL DEFAULT 0.00,
  `shortage_quantity` decimal(12,2) NOT NULL DEFAULT 0.00,
  `status` enum('pending','partially_issued','fulfilled','shortage_purchase_raised','sent_to_department','completed','rejected') NOT NULL DEFAULT 'pending',
  `purchase_request_id` int(11) DEFAULT NULL,
  `requested_by` int(11) NOT NULL,
  `fulfilled_by` int(11) DEFAULT NULL,
  `received_confirmed_at` datetime DEFAULT NULL,
  `received_confirmed_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `department_id` (`department_id`),
  KEY `stock_item_id` (`stock_item_id`),
  KEY `requested_by` (`requested_by`),
  KEY `fulfilled_by` (`fulfilled_by`),
  KEY `fk_dmr_received_by` (`received_confirmed_by`),
  CONSTRAINT `dept_material_requests_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`),
  CONSTRAINT `dept_material_requests_ibfk_2` FOREIGN KEY (`stock_item_id`) REFERENCES `wh_stock_items` (`id`),
  CONSTRAINT `dept_material_requests_ibfk_3` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`),
  CONSTRAINT `dept_material_requests_ibfk_4` FOREIGN KEY (`fulfilled_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_dmr_received_by` FOREIGN KEY (`received_confirmed_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- wh_stock_adjustments (from live dump)
CREATE TABLE IF NOT EXISTS `wh_stock_adjustments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `warehouse_id` int(11) NOT NULL,
  `stock_item_id` int(11) NOT NULL,
  `stock_batch_id` int(11) DEFAULT NULL,
  `adjustment_type` enum('increase','decrease') NOT NULL,
  `quantity` decimal(12,2) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `adjusted_by` int(11) NOT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `warehouse_id` (`warehouse_id`),
  KEY `stock_item_id` (`stock_item_id`),
  KEY `adjusted_by` (`adjusted_by`),
  KEY `idx_an_adj_date_type` (`created_at`,`adjustment_type`),
  KEY `fk_stock_adj_approver` (`approved_by`),
  CONSTRAINT `fk_stock_adj_approver` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- dist_dispatch_payments (from live dump)
CREATE TABLE IF NOT EXISTS `dist_dispatch_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dispatch_id` int(11) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` enum('cash','bank','telebirr') NOT NULL DEFAULT 'cash',
  `bank_account_id` int(11) DEFAULT NULL,
  `reference_no` varchar(100) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `received_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `dispatch_id` (`dispatch_id`),
  KEY `received_by` (`received_by`),
  KEY `idx_an_dpay_created` (`created_at`,`dispatch_id`),
  KEY `fk_dispatch_payment_bank` (`bank_account_id`),
  CONSTRAINT `fk_dispatch_payment_bank` FOREIGN KEY (`bank_account_id`) REFERENCES `fin_bank_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- wh_store_receiving (from live dump)
CREATE TABLE IF NOT EXISTS `wh_store_receiving` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dispatch_code` varchar(50) NOT NULL,
  `source_type` enum('dairy','poultry','fish','feed_production','purchase') NOT NULL,
  `source_reference` varchar(100) DEFAULT NULL,
  `material_request_id` int(11) DEFAULT NULL,
  `warehouse_id` int(11) NOT NULL,
  `stock_item_id` int(11) NOT NULL,
  `sent_quantity` decimal(12,2) NOT NULL,
  `received_quantity` decimal(12,2) DEFAULT NULL,
  `variance_quantity` decimal(12,2) GENERATED ALWAYS AS (`sent_quantity` - coalesce(`received_quantity`,0)) STORED,
  `variance_reason` varchar(255) DEFAULT NULL,
  `status` enum('pending_receipt','stored','sent_to_department','received_full','received_variance','rejected') NOT NULL DEFAULT 'pending_receipt',
  `sent_by` int(11) NOT NULL,
  `sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  `received_by` int(11) DEFAULT NULL,
  `received_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dispatch_code` (`dispatch_code`),
  KEY `warehouse_id` (`warehouse_id`),
  KEY `stock_item_id` (`stock_item_id`),
  KEY `sent_by` (`sent_by`),
  KEY `received_by` (`received_by`),
  KEY `idx_an_recv_src_sent` (`source_type`,`sent_at`),
  CONSTRAINT `wh_store_receiving_ibfk_1` FOREIGN KEY (`warehouse_id`) REFERENCES `wh_warehouses` (`id`),
  CONSTRAINT `wh_store_receiving_ibfk_2` FOREIGN KEY (`stock_item_id`) REFERENCES `wh_stock_items` (`id`),
  CONSTRAINT `wh_store_receiving_ibfk_3` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`),
  CONSTRAINT `wh_store_receiving_ibfk_4` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- fin_cheques (from live dump)
CREATE TABLE IF NOT EXISTS `fin_cheques` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `cheque_type` enum('issued','received') NOT NULL,
  `cheque_number` varchar(60) NOT NULL,
  `bank_name` varchar(100) NOT NULL,
  `bank_account_id` int(11) DEFAULT NULL,
  `payee_or_drawer` varchar(150) NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `issue_date` date NOT NULL,
  `due_date` date NOT NULL,
  `status` enum('pending','cleared','bounced','cancelled') NOT NULL DEFAULT 'pending',
  `cleared_date` date DEFAULT NULL,
  `cleared_bank_account_id` int(11) DEFAULT NULL,
  `transaction_id` int(11) DEFAULT NULL,
  `related_module` varchar(50) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `recorded_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_type` (`cheque_type`),
  KEY `idx_status` (`status`),
  KEY `idx_due_date` (`due_date`),
  KEY `idx_cheque_num` (`cheque_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- permissions (from live dump)
CREATE TABLE IF NOT EXISTS `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `module` varchar(50) NOT NULL,
  `action_code` varchar(50) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_perm` (`module`,`action_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- role_permissions (from live dump)
CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `permission_id` (`permission_id`),
  CONSTRAINT `role_permissions_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_permissions_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- notification_reads (from live dump)
CREATE TABLE IF NOT EXISTS `notification_reads` (
  `notification_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `read_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`notification_id`,`user_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `notification_reads_ibfk_1` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE,
  CONSTRAINT `notification_reads_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- user_2fa_recovery_codes (from live dump)
CREATE TABLE IF NOT EXISTS `user_2fa_recovery_codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `code_hash` varchar(255) NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `user_2fa_recovery_codes_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- rpt_item_unit_map (from live dump)
CREATE TABLE IF NOT EXISTS `rpt_item_unit_map` (
  `stock_item_id` int(11) NOT NULL,
  `business_unit` enum('dairy','poultry','fish','feed_production','veterinary') NOT NULL,
  `source` varchar(40) NOT NULL DEFAULT 'manual',
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`stock_item_id`),
  KEY `idx_an_map_unit` (`business_unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- feed_formulas (from 005_feed_production.sql)
CREATE TABLE IF NOT EXISTS feed_formulas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    code VARCHAR(50) NULL,
    target_animal VARCHAR(50) NOT NULL DEFAULT 'general',
    description TEXT NULL,
    cost_per_kg DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- feed_formula_ingredients (from 005_feed_production.sql)
CREATE TABLE IF NOT EXISTS feed_formula_ingredients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    formula_id INT NOT NULL,
    stock_item_id INT NOT NULL,
    percentage DECIMAL(5,2) NOT NULL,
    notes TEXT NULL,
    INDEX idx_formula (formula_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- feed_production_batches (from 005_feed_production.sql)
CREATE TABLE IF NOT EXISTS feed_production_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_code VARCHAR(50) NULL,
    formula_id INT NOT NULL,
    target_stock_item_id INT NOT NULL,
    planned_quantity_kg DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    produced_quantity_kg DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    produced_by INT NULL,
    production_date DATE NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'in_progress',
    total_raw_cost DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    unit_cost_per_kg DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
    notes TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_formula (formula_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- feed_batch_ingredients (from 005_feed_production.sql)
CREATE TABLE IF NOT EXISTS feed_batch_ingredients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    production_batch_id INT NOT NULL,
    stock_item_id INT NOT NULL,
    required_quantity_kg DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    actual_quantity_kg DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    unit_cost DECIMAL(14,4) NULL,
    total_cost DECIMAL(14,2) NULL,
    INDEX idx_batch (production_batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- vet_treatments (from 006_veterinary.sql)
CREATE TABLE IF NOT EXISTS vet_treatments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subject_type VARCHAR(30) NOT NULL,
    subject_id INT NOT NULL,
    record_date DATE NOT NULL,
    condition_name VARCHAR(150) NULL,
    treatment TEXT NULL,
    medication_stock_item_id INT NULL,
    medication_quantity DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    treatment_cost DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    photo_path VARCHAR(255) NULL,
    vet_id INT NOT NULL,
    notes TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- fin_payroll_payments (from live dump)
CREATE TABLE IF NOT EXISTS `fin_payroll_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `payslip_id` int(11) NOT NULL,
  `amount_paid` decimal(12,2) NOT NULL,
  `payment_date` date NOT NULL,
  `payment_method` varchar(50) DEFAULT 'Cash',
  `notes` varchar(255) DEFAULT NULL,
  `recorded_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `payslip_id` (`payslip_id`),
  KEY `recorded_by` (`recorded_by`),
  CONSTRAINT `fin_payroll_payments_ibfk_1` FOREIGN KEY (`payslip_id`) REFERENCES `fin_payslips` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fin_payroll_payments_ibfk_2` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------------------
-- 2. Columns the code references that sql/schema.sql never creates
--    (exact live-database definitions; ADD COLUMN IF NOT EXISTS: no-op if
--    the column is already there). New columns are NULLable or DEFAULTed,
--    so existing rows are never rewritten.
-- ---------------------------------------------------------------------------
ALTER TABLE `dairy_cows` ADD COLUMN IF NOT EXISTS `photo_path` varchar(255) DEFAULT NULL;
ALTER TABLE `dairy_cows` ADD COLUMN IF NOT EXISTS `purchase_price` decimal(12,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `dairy_milking_sessions` ADD COLUMN IF NOT EXISTS `calf_liters` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dairy_milking_sessions` ADD COLUMN IF NOT EXISTS `other_liters` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dairy_milking_sessions` ADD COLUMN IF NOT EXISTS `notes` text DEFAULT NULL;

ALTER TABLE `dept_material_requests` ADD COLUMN IF NOT EXISTS total_cost DECIMAL(14,2) NOT NULL DEFAULT 0;
ALTER TABLE `dept_material_requests` ADD COLUMN IF NOT EXISTS unit_cost DECIMAL(14,4) NOT NULL DEFAULT 0;

ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `driver_name` varchar(150) DEFAULT NULL;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `shop_id` int(11) DEFAULT NULL;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `unit_price` decimal(12,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `total_price` decimal(12,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `amount_paid` decimal(12,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `payment_status` enum('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid';
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `payment_notes` varchar(255) DEFAULT NULL;
ALTER TABLE `dist_dispatches` ADD COLUMN IF NOT EXISTS `sale_channel` enum('direct_sale','shop_transfer','internal_use') DEFAULT NULL COMMENT 'direct_sale=outside buyer; shop_transfer=to company shop; internal_use=gift/protocol/food at price 0';

ALTER TABLE `dist_vehicles` ADD COLUMN IF NOT EXISTS `default_driver_id` int(11) DEFAULT NULL;
ALTER TABLE `dist_vehicles` ADD COLUMN IF NOT EXISTS `driver_name` varchar(150) DEFAULT NULL;
ALTER TABLE `dist_vehicles` ADD COLUMN IF NOT EXISTS `driver_phone` varchar(50) DEFAULT NULL;

ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `national_id` varchar(50) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `blood_group` varchar(10) DEFAULT 'O+';
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `amharic_name` varchar(150) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `employment_type` enum('permanent','contract','daily','temporary') NOT NULL DEFAULT 'permanent';
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `emergency_contact` varchar(150) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `emergency_contact_phone` varchar(50) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `photo_path` varchar(255) DEFAULT NULL;
ALTER TABLE `employees` ADD COLUMN IF NOT EXISTS `phone_alt` varchar(20) DEFAULT NULL;

ALTER TABLE `feed_harvest_records` ADD COLUMN IF NOT EXISTS `sent_to_store` tinyint(1) NOT NULL DEFAULT 0;

ALTER TABLE `fin_expenses` ADD COLUMN IF NOT EXISTS `bank_account_id` int(11) DEFAULT NULL;
ALTER TABLE `fin_expenses` ADD COLUMN IF NOT EXISTS `withdrawal_type` varchar(60) NOT NULL DEFAULT 'operating_expense';
ALTER TABLE `fin_expenses` ADD COLUMN IF NOT EXISTS `recipient_name` varchar(150) DEFAULT NULL;

ALTER TABLE `fin_purchase_orders` ADD COLUMN IF NOT EXISTS `material_request_id` int(11) DEFAULT NULL;
ALTER TABLE `fin_purchase_orders` ADD COLUMN IF NOT EXISTS `amount_paid` decimal(14,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `fin_purchase_orders` ADD COLUMN IF NOT EXISTS `payment_status` enum('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid';
ALTER TABLE `fin_purchase_orders` ADD COLUMN IF NOT EXISTS `warehouse_id` INT NULL;

ALTER TABLE `fin_purchase_requests` ADD COLUMN IF NOT EXISTS `material_request_id` int(11) DEFAULT NULL;

ALTER TABLE `fin_transactions` ADD COLUMN IF NOT EXISTS `payment_method` enum('bank','cash','telebirr','check') DEFAULT 'bank';
ALTER TABLE `fin_transactions` ADD COLUMN IF NOT EXISTS `reference_number` varchar(64) DEFAULT NULL;

ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_user_id` int(11) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_role_id` int(11) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `target_department_id` int(11) DEFAULT NULL;
ALTER TABLE `notifications` ADD COLUMN IF NOT EXISTS `link_url` varchar(255) DEFAULT NULL;

ALTER TABLE `vet_disease_incidents` ADD COLUMN IF NOT EXISTS `photo_path` varchar(255) DEFAULT NULL;

ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `scheduled_time` time DEFAULT '09:00:00';
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `reminder_1day_sent` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `reminder_2hr_sent` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `reminder_1hr_sent` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `batch_number` varchar(100) DEFAULT NULL;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `dosage` varchar(80) DEFAULT NULL;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `cost` decimal(10,2) NOT NULL DEFAULT 0.00;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `photo_path` varchar(255) DEFAULT NULL;
ALTER TABLE `vet_vaccination_records` ADD COLUMN IF NOT EXISTS `notes` text DEFAULT NULL;

ALTER TABLE `wh_minimum_stock_rules` ADD COLUMN IF NOT EXISTS `daily_burn_override` decimal(10,2) DEFAULT NULL;

-- ---------------------------------------------------------------------------
-- 3a. Columns that an older migration created WITHOUT (must run BEFORE the FKs below) (migration v6 created
--    these two tables with fewer columns than the live database has).
--    ADD COLUMN IF NOT EXISTS: no-op when the column is already there.
-- ---------------------------------------------------------------------------
ALTER TABLE `wh_stock_adjustments` ADD COLUMN IF NOT EXISTS `stock_batch_id` INT NULL;
ALTER TABLE `wh_stock_adjustments` ADD COLUMN IF NOT EXISTS `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending';
ALTER TABLE `wh_stock_adjustments` ADD COLUMN IF NOT EXISTS `approved_by` INT NULL;
ALTER TABLE `wh_stock_adjustments` ADD COLUMN IF NOT EXISTS `approved_at` DATETIME NULL;
ALTER TABLE `wh_stock_adjustments` ADD COLUMN IF NOT EXISTS `rejection_reason` TEXT NULL;
ALTER TABLE `dist_dispatch_payments` ADD COLUMN IF NOT EXISTS `bank_account_id` INT NULL;

-- Widen wh_store_receiving.status to the live enum (migration v2 created it
-- without 'stored' / 'sent_to_department', which the code now writes).
ALTER TABLE `wh_store_receiving` MODIFY COLUMN `status` ENUM('pending_receipt','stored','sent_to_department','received_full','received_variance','rejected') NOT NULL DEFAULT 'pending_receipt';

-- ---------------------------------------------------------------------------
-- 3b. Foreign keys the live database has (guarded: only added when missing).
-- ---------------------------------------------------------------------------
SET @fk_exists := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'dist_dispatch_payments' AND CONSTRAINT_NAME = 'fk_dispatch_payment_bank');
SET @fk_sql := IF(@fk_exists = 0, 'ALTER TABLE `dist_dispatch_payments` ADD CONSTRAINT `fk_dispatch_payment_bank` FOREIGN KEY (`bank_account_id`) REFERENCES `fin_bank_accounts` (`id`) ON DELETE SET NULL', 'SELECT 1');
PREPARE fk_stmt FROM @fk_sql; EXECUTE fk_stmt; DEALLOCATE PREPARE fk_stmt;

SET @fk_exists := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'dist_dispatches' AND CONSTRAINT_NAME = 'fk_dispatch_shop');
SET @fk_sql := IF(@fk_exists = 0, 'ALTER TABLE `dist_dispatches` ADD CONSTRAINT `fk_dispatch_shop` FOREIGN KEY (`shop_id`) REFERENCES `dist_shops` (`id`) ON DELETE SET NULL', 'SELECT 1');
PREPARE fk_stmt FROM @fk_sql; EXECUTE fk_stmt; DEALLOCATE PREPARE fk_stmt;

SET @fk_exists := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'wh_stock_adjustments' AND CONSTRAINT_NAME = 'fk_stock_adj_approver');
SET @fk_sql := IF(@fk_exists = 0, 'ALTER TABLE `wh_stock_adjustments` ADD CONSTRAINT `fk_stock_adj_approver` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL', 'SELECT 1');
PREPARE fk_stmt FROM @fk_sql; EXECUTE fk_stmt; DEALLOCATE PREPARE fk_stmt;

-- ---------------------------------------------------------------------------
-- 4. audit_log name (code writes to audit_log; schema.sql creates audit_logs;
--    migration v6 renames it — but only when v6 runs. Rename here too,
--    guarded, so a schema.sql + 015 install also gets the right name.
-- ---------------------------------------------------------------------------
SET @audit_rename := IF(
  (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs') > 0
  AND (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_log') = 0,
  'RENAME TABLE audit_logs TO audit_log', 'SELECT 1');
PREPARE audit_rename_stmt FROM @audit_rename; EXECUTE audit_rename_stmt; DEALLOCATE PREPARE audit_rename_stmt;

SELECT 'Migration 015 complete' AS result;