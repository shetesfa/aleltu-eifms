-- 027 Bank borrow exact money flow. Run once before deploying PR code.
-- Proceeds account/date + repayment principal/interest split.
ALTER TABLE fin_bank_debts
  ADD COLUMN proceeds_account_id INT NULL AFTER bank_account_id,
  ADD COLUMN disbursement_date DATE NULL AFTER proceeds_account_id,
  ADD COLUMN proceeds_recorded TINYINT(1) NOT NULL DEFAULT 0 AFTER disbursement_date;
ALTER TABLE fin_bank_debt_payments
  ADD COLUMN principal_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER amount,
  ADD COLUMN interest_amount DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER principal_amount;
-- Legacy payments were principal-only settlements.
UPDATE fin_bank_debt_payments SET principal_amount = amount WHERE principal_amount = 0 AND interest_amount = 0;
