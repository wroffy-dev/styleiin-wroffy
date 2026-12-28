-- The cookie consent banner is removed: marketing tags and custom scripts now
-- load on every public page, so a script no longer waits for consent.
-- (Consent on enquiry forms and the CRM consent records are a separate feature
-- and stay.)

ALTER TABLE tracking_scripts
  DROP COLUMN requires_consent;
