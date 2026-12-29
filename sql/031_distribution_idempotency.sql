-- Distribution idempotency (run once): double-click / retry creates one dispatch/payment.
ALTER TABLE dist_dispatches ADD COLUMN idempotency_key VARCHAR(64) NULL, ADD UNIQUE KEY uq_dispatch_idem (idempotency_key);
ALTER TABLE dist_dispatch_payments ADD COLUMN idempotency_key VARCHAR(64) NULL, ADD UNIQUE KEY uq_dispatch_payment_idem (idempotency_key);
