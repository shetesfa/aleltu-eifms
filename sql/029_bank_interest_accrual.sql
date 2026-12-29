-- 029 Bank interest accrual carry-forward. Run once before deploying PR code.
-- Interest = remaining principal * annual rate% * days since
-- disbursement/last interest date / 365. Unpaid interest carries forward
-- so partial interest payment is never lost or double-counted.
ALTER TABLE fin_bank_debts
  ADD COLUMN unpaid_interest DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER interest_rate,
  ADD COLUMN last_interest_date DATE NULL AFTER unpaid_interest;
UPDATE fin_bank_debts SET last_interest_date = disbursement_date WHERE last_interest_date IS NULL;
