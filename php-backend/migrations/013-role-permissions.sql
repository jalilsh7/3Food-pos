-- Role-based page and API permissions for PersiaCoder POS.
CREATE TABLE IF NOT EXISTS app_role_permissions (
  role ENUM('manager','cashier','kitchen') NOT NULL,
  permission_key VARCHAR(40) NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (role, permission_key),
  KEY idx_role_permissions_enabled (role, is_enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_role_permissions (role, permission_key, is_enabled) VALUES
('manager','dashboard',1),('manager','pos',1),('manager','orders',1),('manager','menu',1),
('manager','stock',1),('manager','customers',1),('manager','reports',1),('manager','site-reports',1),
('manager','expenses',1),('manager','sms',1),('manager','users',1),('manager','settings',1),
('cashier','pos',1),('cashier','orders',1),('cashier','customers',1),
('kitchen','orders',1);
