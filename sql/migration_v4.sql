-- Migration v4: support pending_receipt status on purchase orders
-- (fixed 2026-11-28: the old file used `ADD CONSTRAINT IF NOT EXISTS`,
-- which is invalid on MariaDB/MySQL and aborted the migration, and its
-- fp_crops ALTERs targeted a table that does not exist. The status enum
-- below keeps 'draft' — dropping it would break existing draft POs.)

ALTER TABLE fin_purchase_orders
    MODIFY COLUMN status ENUM(
        'draft','pending_approval','approved','sent','pending_receipt','received','cancelled'
    ) NOT NULL DEFAULT 'pending_approval';

-- Warehouse link for a purchase order (no code reads it yet, but the
-- column belongs to the PO record; the FK is added only when missing so
-- the migration stays re-runnable).
ALTER TABLE fin_purchase_orders
    ADD COLUMN IF NOT EXISTS warehouse_id INT NULL AFTER status;

SET @fk_exists := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'fin_purchase_orders' AND CONSTRAINT_NAME = 'fk_po_warehouse');
SET @fk_sql := IF(@fk_exists = 0, 'ALTER TABLE fin_purchase_orders ADD CONSTRAINT fk_po_warehouse FOREIGN KEY (warehouse_id) REFERENCES wh_warehouses(id) ON DELETE SET NULL', 'SELECT 1');
PREPARE fk_stmt FROM @fk_sql; EXECUTE fk_stmt; DEALLOCATE PREPARE fk_stmt;

SELECT 'Migration v4 complete' AS result;
