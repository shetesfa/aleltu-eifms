-- ============================================================================
-- 021_warehouse_deep_review.sql  (2026-12-28 warehouse deep-review fixes)
-- Idempotent: safe to run twice. Take a DB backup first.
-- Run BEFORE deploying the matching PHP (store_issue_stock writes the new
-- wh_stock_issues cost columns; net-zero milk close writes a NULL batch).
-- Safe on the live zero-stock database: no stock/money rows are touched.
-- ============================================================================

-- 1. Canonical manual-receiving source codes (purchase / owner_direct /
--    emergency / other) plus existing farm codes no longer fit the old enum.
ALTER TABLE wh_store_receiving MODIFY COLUMN source_type VARCHAR(60) NOT NULL;
ALTER TABLE wh_stock_receipts MODIFY COLUMN source_type VARCHAR(60) NOT NULL;

-- 2. Proper multi-store: Egg Store / Fish Cold Store get their own classes.
ALTER TABLE wh_warehouses MODIFY COLUMN product_class
  ENUM('milk','feed','medicine','equipment','spare_parts','general','eggs','fish') NOT NULL;

INSERT INTO wh_warehouses (name, product_class, location, requires_cold_storage)
SELECT 'Egg Store', 'eggs', 'Main Site', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_warehouses WHERE name = 'Egg Store');

INSERT INTO wh_warehouses (name, product_class, location, requires_cold_storage)
SELECT 'Fish Cold Store', 'fish', 'Main Site', 1
WHERE NOT EXISTS (SELECT 1 FROM wh_warehouses WHERE name = 'Fish Cold Store');

UPDATE wh_warehouses SET product_class = 'eggs' WHERE name = 'Egg Store';
UPDATE wh_warehouses SET product_class = 'fish' WHERE name = 'Fish Cold Store';

-- 3. Department dispatch cancel/return status.
ALTER TABLE dept_material_requests MODIFY COLUMN status
  ENUM('pending','partially_issued','fulfilled','shortage_purchase_raised','sent_to_department','completed','rejected','cancelled')
  NOT NULL DEFAULT 'pending';

-- 3b. Dispatch cancel status (missing from the original enum; dispatch
--     cancel/return writes it).
ALTER TABLE dist_dispatches MODIFY COLUMN status
  ENUM('planned','dispatched','in_transit','delivered','partially_delivered','failed','cancelled')
  NOT NULL DEFAULT 'planned';

-- 4. Weighted FIFO cost recorded on each stock issue (department costing).
ALTER TABLE wh_stock_issues ADD COLUMN IF NOT EXISTS unit_cost DECIMAL(14,4) NULL;
ALTER TABLE wh_stock_issues ADD COLUMN IF NOT EXISTS total_cost DECIMAL(14,2) NULL;

-- 5. Net-zero milking close records a qty-0 transfer row with no batch.
ALTER TABLE dairy_milk_transfers MODIFY COLUMN stock_batch_id INT NULL;

-- 6. Lookup indexes for the new claim/reference queries (idempotent).
CREATE INDEX IF NOT EXISTS idx_mov_ref ON wh_stock_movements (reference_type, reference_id, movement_type);
CREATE INDEX IF NOT EXISTS idx_recv_source_ref ON wh_store_receiving (source_reference, status);
CREATE INDEX IF NOT EXISTS idx_adj_status_approved ON wh_stock_adjustments (status, approved_at);
CREATE INDEX IF NOT EXISTS idx_batches_item_wh ON wh_stock_batches (stock_item_id, warehouse_id);
CREATE INDEX IF NOT EXISTS idx_pr_milk_farm_ref ON pr_milk_receivings (source_type, source_reference);
