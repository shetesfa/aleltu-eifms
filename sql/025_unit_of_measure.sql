-- Live dairy material_request error: SQLSTATE Unknown column 'm.unit_of_measure'.
-- Correct unit column is wh_stock_items.unit; add unit_of_measure mirror
-- columns (idempotent via information_schema check in app deploy notes:
-- run once; MySQL has no ADD COLUMN IF NOT EXISTS).
ALTER TABLE dept_material_requests ADD COLUMN unit_of_measure VARCHAR(20) NULL;
ALTER TABLE wh_stock_items ADD COLUMN unit_of_measure VARCHAR(20) NULL;
UPDATE wh_stock_items SET unit_of_measure = unit WHERE unit_of_measure IS NULL;
