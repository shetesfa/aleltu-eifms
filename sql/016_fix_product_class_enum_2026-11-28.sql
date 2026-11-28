-- ============================================================================
-- Migration 016 — 2026-11-28 (error-hunt, part of PR #2)
-- wh_stock_items.product_class is an ENUM without the classes the code
-- already expects: the fish department's profitability uses 'fish' and
-- 'fingerlings', poultry uses 'eggs', 'poultry_meat', 'birds'. Fish item
-- 11 ("ትኩስ ዓሳ") therefore sits with a blank class and groups under
-- nothing in revenue reports. Extend the enum and classify it.
-- Safe to re-run (ALTER to the same definition is a no-op).
-- ============================================================================

ALTER TABLE wh_stock_items
MODIFY product_class ENUM('milk','feed','medicine','equipment','spare_parts','general','fish','fingerlings','eggs','poultry_meat','birds') NOT NULL;

UPDATE wh_stock_items
SET product_class = 'fish'
WHERE id = 11 AND (product_class IS NULL OR product_class = '');

SELECT 'Migration 016 complete' AS result;
