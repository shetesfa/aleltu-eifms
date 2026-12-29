-- Cheque single-booking + partial PO receipt cap (run ONCE, before Plesk pull).
-- Model: money books ONCE at PO payment / expense approval / dispatch sale
-- payment. A cheque created by that payment is LINKED (linked_source_* +
-- transaction_id = the one booking); clearing it later is memo-only and
-- must never deduct/add again. Standalone (unlinked) cheques still book
-- on clear. Bounce/cancel of a linked cheque reverses the one booking
-- and reopens the PO/expense/dispatch.
ALTER TABLE fin_cheques ADD COLUMN linked_source_table VARCHAR(60) NULL, ADD COLUMN linked_source_id INT NULL, ADD INDEX idx_cheque_linked (linked_source_table, linked_source_id);
-- Partial PO receipt: payment/payable capped at received_quantity x unit_price.
ALTER TABLE fin_purchase_orders ADD COLUMN received_quantity DECIMAL(12,2) NOT NULL DEFAULT 0;
UPDATE fin_purchase_orders SET received_quantity = quantity WHERE status = 'received';
-- Expense payment method so a cheque expense auto-creates its linked cheque.
ALTER TABLE fin_expenses ADD COLUMN payment_method VARCHAR(20) NOT NULL DEFAULT 'bank', ADD COLUMN cheque_number VARCHAR(60) NULL;
