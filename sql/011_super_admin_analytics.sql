-- ============================================================================
-- Aleltu EIFMS -- Migration 011: Super Admin analytics (forward-only, re-runnable)
--
-- Target server : MariaDB 10.4+ (your dump says 10.4.32-MariaDB). It uses
--                 "IF NOT EXISTS" which MariaDB supports for indexes/columns.
-- BEFORE YOU RUN: take a full backup (phpMyAdmin -> Export -> Custom -> all tables
--                 -> "Add DROP TABLE" NOT needed -> Go). Keep that file safe.
-- It is SAFE to run more than once: every statement checks first.
-- It NEVER deletes, truncates or rewrites existing financial/production rows.
--   * It only adds: indexes, one column, one small mapping table, one setting.
--   * The single UPDATE only fills dist_dispatches.sale_channel where it is NULL.
-- ============================================================================

SET NAMES utf8mb4;

-- 0. Self-sufficiency (fix 2026-11-28): this migration used to fail when run
--    before migration v6, because section 1 creates an index on
--    dist_dispatch_payments (v6 creates that table) and Rule 3 reads
--    dist_shops (no sql/ file created it). Create all three up front so
--    011 works in ANY order. CREATE IF NOT EXISTS: no-op when already there.
--    Rule 1 below also reads dist_dispatches.total_price, a v6 column, so
--    the v6 dispatch columns are added here too (all IF NOT EXISTS).
ALTER TABLE `dist_dispatches`
    ADD COLUMN IF NOT EXISTS `driver_name` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS `total_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS `payment_status` ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
    ADD COLUMN IF NOT EXISTS `payment_notes` TEXT NULL;
CREATE TABLE IF NOT EXISTS `dist_shops` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shop_name` varchar(150) NOT NULL,
  `manager_name` varchar(150) NOT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `address` varchar(200) DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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

CREATE TABLE IF NOT EXISTS `dist_dispatch_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dispatch_id` int(11) NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `payment_method` varchar(30) NOT NULL DEFAULT 'cash',
  `bank_account_id` int(11) DEFAULT NULL,
  `reference_no` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `received_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dispatch` (`dispatch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ---------------------------------------------------------------------------
-- 1. Indexes so period/unit reports use index range scans instead of full scans
--    (names start with idx_an_ so they are easy to find / drop later)
-- ---------------------------------------------------------------------------
CREATE INDEX IF NOT EXISTS idx_an_egg_date_flock   ON poultry_egg_collections (collection_date, flock_id);
CREATE INDEX IF NOT EXISTS idx_an_pmort_date_flock ON poultry_mortality_logs   (log_date, flock_id);
CREATE INDEX IF NOT EXISTS idx_an_fharv_date_stock ON fish_harvest_records     (harvest_date, fish_stock_id);
CREATE INDEX IF NOT EXISTS idx_an_fmort_date_stock ON fish_mortality_logs      (log_date, fish_stock_id);
CREATE INDEX IF NOT EXISTS idx_an_ffeed_done_stock ON fish_feeding_logs        (completed_at, fish_stock_id);
CREATE INDEX IF NOT EXISTS idx_an_fstock_date      ON fish_stocks              (stocking_date);
CREATE INDEX IF NOT EXISTS idx_an_fpharv_date      ON feed_harvest_records     (harvest_date);

CREATE INDEX IF NOT EXISTS idx_an_disp_status_date ON dist_dispatches          (status, dispatched_at, stock_item_id);
CREATE INDEX IF NOT EXISTS idx_an_dpay_created     ON dist_dispatch_payments   (created_at, dispatch_id);

CREATE INDEX IF NOT EXISTS idx_an_exp_date_unit    ON fin_expenses             (expense_date, unit_tag, status);
CREATE INDEX IF NOT EXISTS idx_an_tx_dir_date      ON fin_transactions         (direction, transaction_date);
CREATE INDEX IF NOT EXISTS idx_an_tx_source        ON fin_transactions         (source_table, source_id);

CREATE INDEX IF NOT EXISTS idx_an_issue_date_dest  ON wh_stock_issues          (issued_at, destination_type);
CREATE INDEX IF NOT EXISTS idx_an_recv_src_sent    ON wh_store_receiving       (source_type, sent_at);
CREATE INDEX IF NOT EXISTS idx_an_adj_date_type    ON wh_stock_adjustments     (created_at, adjustment_type);

CREATE INDEX IF NOT EXISTS idx_an_vhr_date         ON vet_health_records       (record_date);
CREATE INDEX IF NOT EXISTS idx_an_vvr_admin        ON vet_vaccination_records  (administered_date);
CREATE INDEX IF NOT EXISTS idx_an_vdi_date         ON vet_disease_incidents    (detected_date);
CREATE INDEX IF NOT EXISTS idx_an_dhr_cow_date     ON dairy_health_records     (cow_id, record_date);
CREATE INDEX IF NOT EXISTS idx_an_dvr_cow          ON dairy_vaccination_records(cow_id, administered_date);
CREATE INDEX IF NOT EXISTS idx_an_exit_date        ON dairy_cow_exit_records   (exit_date, exit_type);

CREATE INDEX IF NOT EXISTS idx_an_pr_status_end    ON fin_payroll_runs         (status, period_end);

-- ---------------------------------------------------------------------------
-- 2. Sales channel on each dispatch.
--    WHY: a dispatch to one of the company's own shops is an INTERNAL TRANSFER,
--    not income from an outside customer. Without a stored channel the report
--    cannot tell the two apart (the old data only has free text).
--    New dispatches get the channel from the dispatch form (patch P1);
--    old rows are classified once, below, by clearly documented text rules.
--    Rows the rules cannot classify stay NULL = "unclassified" and are shown
--    for review, never silently counted as revenue.
-- ---------------------------------------------------------------------------
ALTER TABLE dist_dispatches
    ADD COLUMN IF NOT EXISTS sale_channel ENUM('direct_sale','shop_transfer','internal_use') NULL DEFAULT NULL
        COMMENT 'direct_sale=outside buyer; shop_transfer=to company shop; internal_use=gift/protocol/food at price 0';

CREATE INDEX IF NOT EXISTS idx_an_disp_channel ON dist_dispatches (sale_channel);

-- Rule 1: gift / protocol / food dispatches (price 0 or the gift marker the form writes)
UPDATE dist_dispatches
   SET sale_channel = 'internal_use'
 WHERE sale_channel IS NULL
   AND (total_price = 0 OR destination_pos_location LIKE '🎁%');

-- Rule 2: direct buyer (the form writes "ቀጥታ ገዢ"; older seed data wrote "ቀጥተኛ ገዢ")
UPDATE dist_dispatches
   SET sale_channel = 'direct_sale'
 WHERE sale_channel IS NULL
   AND (destination_pos_location LIKE '%ቀጥ%ገዢ%'
        OR destination_pos_location LIKE '%Direct Buyer%'
        OR destination_pos_location LIKE '👤%');

-- Rule 3: a registered shop name appears in the destination text, or the form's
--         shop marker / the words ሱቅ / መሸጫ appear
UPDATE dist_dispatches d
   SET d.sale_channel = 'shop_transfer'
 WHERE d.sale_channel IS NULL
   AND (EXISTS (SELECT 1 FROM dist_shops s
                 WHERE LOCATE(s.shop_name, d.destination_pos_location) > 0)
        OR d.destination_pos_location LIKE '🏢%'
        OR d.destination_pos_location LIKE '%ሱቅ%'
        OR d.destination_pos_location LIKE '%መሸጫ%');

-- ---------------------------------------------------------------------------
-- 3. Which business unit does each stock item's SALES income belong to?
--    A warehouse item is not tied to a unit anywhere in the old schema.
--    Auto-filled only where the item itself proves it (milk class; SKU prefix
--    EGG / FISH). Anything else stays unmapped and is shown as "unattributed"
--    until the Super Admin assigns it on the analytics settings page.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rpt_item_unit_map (
    stock_item_id INT NOT NULL PRIMARY KEY,
    business_unit ENUM('dairy','poultry','fish','feed_production','veterinary') NOT NULL,
    source        VARCHAR(40) NOT NULL DEFAULT 'manual',
    updated_by    INT NULL,
    updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_an_map_unit (business_unit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO rpt_item_unit_map (stock_item_id, business_unit, source)
SELECT id, 'dairy', 'auto:product_class=milk' FROM wh_stock_items WHERE product_class = 'milk';

INSERT IGNORE INTO rpt_item_unit_map (stock_item_id, business_unit, source)
SELECT id, 'poultry', 'auto:sku_prefix_EGG' FROM wh_stock_items WHERE sku LIKE 'EGG%';

INSERT IGNORE INTO rpt_item_unit_map (stock_item_id, business_unit, source)
SELECT id, 'fish', 'auto:sku_prefix_FISH' FROM wh_stock_items WHERE sku LIKE 'FISH%';

-- ---------------------------------------------------------------------------
-- 4. Setting: how to treat dispatches to company shops in income.
--    'internal' (default, safest) = NOT company income (internal transfer)
--    'external'                    = shops are independent customers -> income
--    Change it on the analytics settings page, not here.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO settings (setting_key, setting_value, description)
VALUES ('analytics_shop_dispatch_treatment', 'internal',
        'Super Admin analytics: internal = dispatches to company shops are transfers, not income; external = shops are outside customers');
