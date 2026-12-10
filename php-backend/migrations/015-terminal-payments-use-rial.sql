-- New terminal payment rows are stored in Iranian rial (IRR).
-- Existing rows retain their original currency and amount for audit safety.
ALTER TABLE pos_terminal_payments
  MODIFY currency CHAR(3) NOT NULL DEFAULT 'IRR';
