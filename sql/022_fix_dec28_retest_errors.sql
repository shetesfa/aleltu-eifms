-- ============================================================================
-- 022_fix_dec28_retest_errors.sql  (2026-12-28 retest fixes)
-- Idempotent: safe to run twice. Take a DB backup first.
-- Fixes: FEED-FISH-01 stock item never seeded (fish feeding always failed
--        with "not configured"); dairy_milk_transfers one-transfer-per-
--        milking-session guard for databases created without it.
-- Safe on the live zero-stock database: no stock/money rows are touched.
-- ============================================================================

-- 1. Fish feed item. fish_log_feeding() looks up sku FEED-FISH-01 exactly
--    and refuses to guess an id, but no seed ever created it, so every
--    fish feeding entry failed. Class 'feed' + partition 'feed_nutrition'
--    puts it in the Feed Store (resolve_warehouse_for_item: feed class
--    wins over the fish department scope); unit kg matches the feeding
--    quantity. Name deliberately avoids the word "Fish" and ዓሣ so the
--    pond harvest item picker (sku LIKE 'FISH%' OR name LIKE '%Fish%' /
--    '%ዓሣ%') never offers feed as a harvest item.
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'FEED-FISH-01', 'Tilapia Feed', 'feed', 'fish', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'FEED-FISH-01');

-- If the item was created by hand with wrong class/partition/unit, repair
-- the routing fields (name and balances are left alone).
UPDATE wh_stock_items
SET product_class = 'feed', department_scope = 'fish',
    partition_code = 'feed_nutrition', unit = 'kg'
WHERE sku = 'FEED-FISH-01'
  AND (product_class <> 'feed' OR department_scope IS NULL
       OR department_scope <> 'fish' OR partition_code <> 'feed_nutrition'
       OR unit <> 'kg');

-- 2. One milk transfer per milking session. sql/018 already declares
--    UNIQUE KEY uq_dairy_milk_transfer_session (milking_session_id), so on
--    a database built from 018 this is a no-op; on a database where the
--    table was created without it, this adds the guard that stops a
--    double submit / retry from crediting Raw Milk twice for one session.
--    (Live DB is at zero, so no duplicate rows can block index creation.)
CREATE UNIQUE INDEX IF NOT EXISTS uq_dairy_milk_transfer_session
  ON dairy_milk_transfers (milking_session_id);

-- 3. Department rows the material-request pages require. Dec 28 dairy
--    feed-request page returned HTTP 500: material_request_shared.php
--    threw when the DAIRY department row was missing (cleanup zeroing).
--    Re-seed the schema departments idempotently (existing rows untouched).
INSERT INTO departments (name, code, business_unit)
SELECT 'Management & Administration', 'MGMT', 'management'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'MGMT');
INSERT INTO departments (name, code, business_unit)
SELECT 'Dairy Operations', 'DAIRY', 'dairy'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'DAIRY');
INSERT INTO departments (name, code, business_unit)
SELECT 'Poultry Operations', 'POULTRY', 'poultry'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'POULTRY');
INSERT INTO departments (name, code, business_unit)
SELECT 'Fish Operations', 'FISH', 'fish'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'FISH');
INSERT INTO departments (name, code, business_unit)
SELECT 'Feed Production & Agronomy', 'FEED', 'feed_production'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'FEED');
INSERT INTO departments (name, code, business_unit)
SELECT 'Veterinary & Animal Health', 'VET', 'veterinary'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'VET');
INSERT INTO departments (name, code, business_unit)
SELECT 'Warehouse & Logistics', 'WH', 'warehouse'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'WH');
INSERT INTO departments (name, code, business_unit)
SELECT 'Finance & Accounting', 'FIN', 'finance'
WHERE NOT EXISTS (SELECT 1 FROM departments WHERE code = 'FIN');
