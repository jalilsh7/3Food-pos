-- Track card payment independently from kitchen/order fulfillment status.
ALTER TABLE pos_orders
  ADD COLUMN payment_status ENUM('not_required','pending','paid','failed','cancelled')
  NOT NULL DEFAULT 'not_required' AFTER payment_method;

-- Existing historical card orders predate asynchronous terminal reconciliation.
-- Preserve their historical interpretation as paid; new card orders are explicitly pending.
UPDATE pos_orders
SET payment_status = CASE
  WHEN payment_method = 'card' THEN 'paid'
  ELSE 'not_required'
END;
