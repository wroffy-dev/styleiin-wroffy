-- Deskzo CRM: delivery state of each lead sent to Deskzo's Lead Capture API.
-- The connection itself (address, Key ID, encrypted Secret) lives in the
-- "deskzo" settings group.

ALTER TABLE leads
  ADD COLUMN deskzo_status    ENUM('PENDING','SENT','FAILED') NULL,
  ADD COLUMN deskzo_reference VARCHAR(200) NULL,
  ADD COLUMN deskzo_error     VARCHAR(2000) NULL,
  ADD COLUMN deskzo_attempts  INT NOT NULL DEFAULT 0,
  ADD COLUMN deskzo_synced_at DATETIME NULL,
  ADD COLUMN deskzo_retry_at  DATETIME NULL,
  ADD KEY idx_leads_deskzo_status (deskzo_status),
  ADD KEY idx_leads_deskzo_retry (deskzo_retry_at);

ALTER TABLE lead_activities
  MODIFY type ENUM('CREATED','STATUS_CHANGED','ASSIGNED','NOTE_ADDED','EMAIL_SENT','CALL_LOGGED','MEETING_LOGGED','FOLLOW_UP_SET','UPDATED','CONVERTED','CRM_SYNC') NOT NULL;
