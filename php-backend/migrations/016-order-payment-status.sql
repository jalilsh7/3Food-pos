-- Track card payment independently from kitchen/order fulfillment status.
ALTER TABLE pos_orders
  ADD COLUMN payment_status ENUM('not_required','pending','paid','failed','cancelled')
  NOT NULL DEFAULT 'not_required' AFTER payment_method;

-- Existing card orders were created only after an approved terminal payment in the old flow.
UPDATE pos_orders
SET payment_status = CASE WHEN payment_method = 'card' THEN 'paid' ELSE 'not_required' END;
