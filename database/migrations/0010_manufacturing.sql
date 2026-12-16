-- Manufacturing content for corporate websites (Admin → Manufacturing).
-- Every site database has these tables; each site fills only what it needs.
--
-- Facts that must be checked before they appear in public (facilities,
-- technology partners, certifications, milestones) carry `verified`.
-- The application refuses to publish an unverified row, and an edit by
-- someone without the manufacturing.verify permission sends a verified row
-- back to unverified (see App\Services\Manufacturing).

CREATE TABLE capabilities (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(200) NOT NULL,
  slug             VARCHAR(160) NOT NULL,
  summary          TEXT NULL,
  description      MEDIUMTEXT NULL,
  icon             VARCHAR(60)  NULL,
  image_id         BIGINT UNSIGNED NULL,
  process_steps    JSON NULL,
  lifecycle        ENUM('CURRENT','FUTURE') NOT NULL DEFAULT 'CURRENT',
  status           ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  sort_order       INT NOT NULL DEFAULT 0,
  seo_title        VARCHAR(255) NULL,
  seo_description  TEXT NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  UNIQUE KEY uq_capabilities_slug (slug),
  KEY idx_capabilities_status (status, sort_order),
  KEY idx_capabilities_lifecycle (lifecycle, status),
  KEY idx_capabilities_image (image_id),
  CONSTRAINT fk_capabilities_image FOREIGN KEY (image_id) REFERENCES media (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE manufacturing_units (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name               VARCHAR(200) NOT NULL,
  code               VARCHAR(40)  NULL,
  slug               VARCHAR(160) NOT NULL,
  legal_entity       VARCHAR(200) NULL,
  address            TEXT NULL,
  city               VARCHAR(120) NULL,
  state              VARCHAR(120) NULL,
  pincode            VARCHAR(20)  NULL,
  country            VARCHAR(120) NULL,
  site_area          DECIMAL(14,2) NULL,
  built_up_area      DECIMAL(14,2) NULL,
  area_unit          ENUM('SQFT','SQM','ACRE') NOT NULL DEFAULT 'SQFT',
  workforce          INT NULL,
  processes          JSON NULL,
  summary            TEXT NULL,
  image_id           BIGINT UNSIGNED NULL,
  map_url            VARCHAR(500) NULL,
  status             ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  sort_order         INT NOT NULL DEFAULT 0,
  verified           TINYINT(1) NOT NULL DEFAULT 0,
  verified_by_id     BIGINT UNSIGNED NULL,
  verified_at        DATETIME NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at         DATETIME NULL,
  UNIQUE KEY uq_units_slug (slug),
  KEY idx_units_status (status, verified, sort_order),
  KEY idx_units_image (image_id),
  KEY idx_units_verified_by (verified_by_id),
  CONSTRAINT fk_units_image FOREIGN KEY (image_id) REFERENCES media (id) ON DELETE SET NULL,
  CONSTRAINT fk_units_verified_by FOREIGN KEY (verified_by_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE technology_partners (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(200) NOT NULL,
  slug             VARCHAR(160) NOT NULL,
  country          VARCHAR(120) NULL,
  logo_id          BIGINT UNSIGNED NULL,
  website_url      VARCHAR(500) NULL,
  process_area     VARCHAR(200) NULL,
  description      TEXT NULL,
  since_year       SMALLINT NULL,
  status           ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  sort_order       INT NOT NULL DEFAULT 0,
  verified         TINYINT(1) NOT NULL DEFAULT 0,
  verified_by_id   BIGINT UNSIGNED NULL,
  verified_at      DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  UNIQUE KEY uq_partners_slug (slug),
  KEY idx_partners_status (status, verified, sort_order),
  KEY idx_partners_logo (logo_id),
  KEY idx_partners_verified_by (verified_by_id),
  CONSTRAINT fk_partners_logo FOREIGN KEY (logo_id) REFERENCES media (id) ON DELETE SET NULL,
  CONSTRAINT fk_partners_verified_by FOREIGN KEY (verified_by_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE certifications (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(200) NOT NULL,
  slug             VARCHAR(160) NOT NULL,
  standard         VARCHAR(120) NULL,
  issuing_body     VARCHAR(200) NULL,
  certificate_no   VARCHAR(120) NULL,
  holder_entity    VARCHAR(200) NOT NULL,
  scope            TEXT NULL,
  valid_from       DATE NULL,
  valid_until      DATE NULL,
  image_id         BIGINT UNSIGNED NULL,
  document_id      BIGINT UNSIGNED NULL,
  status           ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  sort_order       INT NOT NULL DEFAULT 0,
  verified         TINYINT(1) NOT NULL DEFAULT 0,
  verified_by_id   BIGINT UNSIGNED NULL,
  verified_at      DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  UNIQUE KEY uq_certifications_slug (slug),
  KEY idx_certifications_status (status, verified, sort_order),
  KEY idx_certifications_valid (valid_until),
  KEY idx_certifications_image (image_id),
  KEY idx_certifications_document (document_id),
  KEY idx_certifications_verified_by (verified_by_id),
  CONSTRAINT fk_certifications_image FOREIGN KEY (image_id) REFERENCES media (id) ON DELETE SET NULL,
  CONSTRAINT fk_certifications_document FOREIGN KEY (document_id) REFERENCES media (id) ON DELETE SET NULL,
  CONSTRAINT fk_certifications_verified_by FOREIGN KEY (verified_by_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE milestones (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  slug             VARCHAR(160) NOT NULL,
  year             SMALLINT NOT NULL,
  month            TINYINT NULL,
  title            VARCHAR(200) NOT NULL,
  description      TEXT NULL,
  image_id         BIGINT UNSIGNED NULL,
  status           ENUM('DRAFT','PUBLISHED','ARCHIVED') NOT NULL DEFAULT 'DRAFT',
  sort_order       INT NOT NULL DEFAULT 0,
  verified         TINYINT(1) NOT NULL DEFAULT 0,
  verified_by_id   BIGINT UNSIGNED NULL,
  verified_at      DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at       DATETIME NULL,
  UNIQUE KEY uq_milestones_slug (slug),
  KEY idx_milestones_status (status, verified, year),
  KEY idx_milestones_image (image_id),
  KEY idx_milestones_verified_by (verified_by_id),
  CONSTRAINT fk_milestones_image FOREIGN KEY (image_id) REFERENCES media (id) ON DELETE SET NULL,
  CONSTRAINT fk_milestones_verified_by FOREIGN KEY (verified_by_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Future products stay separate from the current range.
ALTER TABLE products
  ADD COLUMN lifecycle ENUM('CURRENT','FUTURE') NOT NULL DEFAULT 'CURRENT' AFTER status,
  ADD KEY idx_products_lifecycle (lifecycle, status);
