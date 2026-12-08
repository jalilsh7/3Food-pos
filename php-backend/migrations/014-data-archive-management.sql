-- Reversible archive support for manager data maintenance.
ALTER TABLE pos_orders
  ADD COLUMN archived_at DATETIME NULL,
  ADD COLUMN archived_by BIGINT UNSIGNED NULL,
  ADD KEY idx_pos_orders_archived_created (archived_at, created_at),
  ADD CONSTRAINT fk_pos_orders_archived_by FOREIGN KEY (archived_by) REFERENCES app_users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS pos_data_archive (
  archive_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  resource VARCHAR(40) NOT NULL,
  record_id VARCHAR(100) NOT NULL,
  payload JSON NOT NULL,
  original_updated_by BIGINT UNSIGNED NULL,
  original_created_at DATETIME NULL,
  original_updated_at DATETIME NULL,
  archived_by BIGINT UNSIGNED NULL,
  archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (archive_id),
  UNIQUE KEY uq_pos_data_archive_record (resource, record_id),
  KEY idx_pos_data_archive_resource_time (resource, archived_at),
  CONSTRAINT fk_pos_data_archive_actor FOREIGN KEY (archived_by) REFERENCES app_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
