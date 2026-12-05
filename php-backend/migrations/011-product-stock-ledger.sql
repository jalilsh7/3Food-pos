-- Apply once to existing V2 databases. Back up the database first.
ALTER TABLE pos_order_effects
  MODIFY COLUMN effect_type ENUM('ingredient','product','customer') NOT NULL;
