-- Track card payment independently from kitchen/order fulfillment status.
ALTER TABLE pos_orders
  ADD COLUMN payment_status ENUM('not_required','pending','paid','failed','cancelled')
  NOT NULL DEFAULT 'not_required' AFTER payment_method;

-- Preserve historical interpretation for existing records.
UPDATE pos_orders
SET payment_status = CASE WHEN payment_method = 'card' THEN 'paid' ELSE 'not_required' END;
