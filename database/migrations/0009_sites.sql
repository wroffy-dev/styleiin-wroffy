-- Several websites from one installation (App\Core\Sites): which sites each
-- staff member may work on. Edited in the primary site's database only; every
-- other site database holds a copy, kept in step by Sites::replicateIdentity().
-- Super Admin may work on every site without rows here.

CREATE TABLE user_sites (
  user_id    BIGINT UNSIGNED NOT NULL,
  site_key   VARCHAR(32) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, site_key),
  KEY idx_user_sites_site (site_key),
  CONSTRAINT fk_user_sites_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
