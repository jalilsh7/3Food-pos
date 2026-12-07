-- Add an explicit transport mode while preserving every existing LAN terminal.
-- Central PC-POS does not use a terminal IP/port; credentials are intentionally
-- not stored by this migration and must be handled by a future secure secret store.
ALTER TABLE pos_payment_terminals
  ADD COLUMN connection_mode ENUM('lan_ssp1126','central_pcpos') NOT NULL DEFAULT 'lan_ssp1126' AFTER connection_type,
  MODIFY COLUMN host VARCHAR(45) NULL,
  MODIFY COLUMN port SMALLINT UNSIGNED NULL;

CREATE INDEX idx_payment_terminals_connection_mode
  ON pos_payment_terminals (connection_mode, enabled);
