-- ============================================================================
-- 020_fix_dec28_flow_bugs.sql  (2026-12-28 live flow-test fixes)
-- Idempotent: safe to run twice. Take a DB backup first.
-- Fixes: dispatch vehicle optional, egg item/store, raw feed ingredients,
--        Cash/CBE/Telebirr accounts, safe duplicate Oromia seed removal.
-- ============================================================================

-- 1. Dispatch: vehicle/driver optional (walk-in direct sale has no vehicle).
--    Nullable FK still enforces a real vehicle when one is chosen.
ALTER TABLE dist_dispatches MODIFY COLUMN vehicle_id INT NULL;
ALTER TABLE dist_dispatches MODIFY COLUMN driver_id INT NULL;

-- 2. Egg stock item + Egg Store (egg transfer looked up EGG-TABLE-01, never seeded).
ALTER TABLE wh_stock_items MODIFY product_class
  ENUM('milk','feed','medicine','equipment','spare_parts','general','fish','fingerlings','eggs','poultry_meat','birds') NOT NULL;

INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'EGG-TABLE-01', 'Table Eggs (ዕንቁላል)', 'eggs', 'poultry', 'finished_products', 'pcs', 1
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'EGG-TABLE-01');

INSERT INTO wh_warehouses (name, product_class, location, requires_cold_storage)
SELECT 'Egg Store', 'general', 'Main Site', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_warehouses WHERE name = 'Egg Store');

-- 3. Raw feed ingredients (SKU prefix RAW- = raw; FEED- = finished feed).
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-MAIZE-BRAN', 'Maize Bran', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-MAIZE-BRAN');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-WHEAT-BRAN', 'Wheat Bran', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-WHEAT-BRAN');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-MAIZE-GRAIN', 'Crushed Maize Grain', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-MAIZE-GRAIN');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-SOYBEAN-MEAL', 'Soybean Meal', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-SOYBEAN-MEAL');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-SUNFLOWER-CAKE', 'Sunflower Cake', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-SUNFLOWER-CAKE');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-NOUG-CAKE', 'Noug Cake', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-NOUG-CAKE');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-LIMESTONE', 'Limestone Powder', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-LIMESTONE');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-SALT', 'Salt', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-SALT');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-PREMIX', 'Vitamin/Mineral Premix', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-PREMIX');
INSERT INTO wh_stock_items (sku, name, product_class, department_scope, partition_code, unit, is_perishable)
SELECT 'RAW-MOLASSES', 'Molasses', 'feed', 'feed_production', 'feed_nutrition', 'kg', 0
WHERE NOT EXISTS (SELECT 1 FROM wh_stock_items WHERE sku = 'RAW-MOLASSES');

-- Finished feeds belong to the feed partition (fresh seeds defaulted wrong).
UPDATE wh_stock_items SET partition_code = 'feed_nutrition'
WHERE sku IN ('FEED-LAYER', 'FEED-DAIRY-MIX') AND partition_code <> 'feed_nutrition';

-- 4. Finance accounts: Cash + CBE + Telebirr must exist (zero opening;
--    real opening balances are entered by the owner in the UI, never seeded).
--    Placeholder account numbers: edit in Finance > Bank Accounts with real ones.
INSERT INTO fin_bank_accounts (bank_name, account_type, account_name, account_number, opening_balance, current_balance)
SELECT 'Cash Safe', 'cash', 'Petty Cash Vault', 'CASH-001', 0, 0
WHERE NOT EXISTS (SELECT 1 FROM fin_bank_accounts WHERE account_type = 'cash');

INSERT INTO fin_bank_accounts (bank_name, account_type, account_name, account_number, opening_balance, current_balance)
SELECT 'Commercial Bank of Ethiopia (CBE)', 'bank', 'Aleltu Farm - CBE Account', 'CBE-001', 0, 0
WHERE NOT EXISTS (SELECT 1 FROM fin_bank_accounts WHERE account_number = 'CBE-001' OR bank_name LIKE '%CBE%' OR bank_name LIKE '%Commercial Bank of Ethiopia%');

INSERT INTO fin_bank_accounts (bank_name, account_type, account_name, account_number, opening_balance, current_balance)
SELECT 'Telebirr', 'mobile', 'Aleltu Farm - Telebirr', 'TELEBIRR-001', 0, 0
WHERE NOT EXISTS (SELECT 1 FROM fin_bank_accounts WHERE account_type = 'mobile');

-- 5. Safe duplicate-seed removal: delete a later duplicate account ONLY when
--    both balances are 0 and nothing references it anywhere. If a duplicate
--    holds money or history it is kept untouched for manual review.
DELETE dup FROM fin_bank_accounts dup
JOIN fin_bank_accounts keep_acc
  ON keep_acc.account_number = dup.account_number AND keep_acc.id < dup.id
WHERE dup.opening_balance = 0 AND dup.current_balance = 0
  AND NOT EXISTS (SELECT 1 FROM fin_transactions t WHERE t.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_expenses e WHERE e.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_cheques c WHERE c.bank_account_id = dup.id OR c.cleared_bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM dist_dispatch_payments p WHERE p.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_bank_debts d WHERE d.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_bank_debt_payments dp WHERE dp.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_contract_payments cp WHERE cp.bank_account_id = dup.id)
  AND NOT EXISTS (SELECT 1 FROM fin_staff_loans sl WHERE sl.bank_account_id = dup.id);

-- 6. Backfill unlinked cash/telebirr transactions onto the real accounts so
--    they count in Total Money (unlinked bank/check left for manual choice:
--    Oromia vs CBE is ambiguous).
UPDATE fin_transactions t
JOIN fin_bank_accounts a ON a.account_type = 'cash'
SET t.bank_account_id = a.id
WHERE t.bank_account_id IS NULL AND t.payment_method = 'cash'
  AND a.id = (SELECT MIN(id) FROM fin_bank_accounts WHERE account_type = 'cash');

UPDATE fin_transactions t
JOIN fin_bank_accounts a ON a.account_type = 'mobile'
SET t.bank_account_id = a.id
WHERE t.bank_account_id IS NULL AND t.payment_method IN ('telebirr', 'mobile')
  AND a.id = (SELECT MIN(id) FROM fin_bank_accounts WHERE account_type = 'mobile');
