-- Page SEO completeness: what a page shows when it is shared on X/Twitter, and
-- which schema.org page type it is. All optional; empty values fall back to
-- the Open Graph fields and to a plain WebPage.

ALTER TABLE pages
  ADD COLUMN twitter_title       VARCHAR(255) NULL AFTER og_image_id,
  ADD COLUMN twitter_description TEXT NULL AFTER twitter_title,
  ADD COLUMN twitter_image_id    BIGINT UNSIGNED NULL AFTER twitter_description,
  ADD COLUMN schema_type         VARCHAR(40) NULL AFTER twitter_image_id,
  ADD KEY idx_pages_twitter_image (twitter_image_id),
  ADD CONSTRAINT fk_pages_twitter_image FOREIGN KEY (twitter_image_id) REFERENCES media (id) ON DELETE SET NULL;
