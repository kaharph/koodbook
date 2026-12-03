-- =====================================================================
-- Message reports
-- =====================================================================
-- Reports can now point at a direct or project-room message. The existing
-- one-open-report-per-person rule extends to message_id.

ALTER TABLE reports
  ADD COLUMN IF NOT EXISTS message_id BIGINT UNSIGNED NULL AFTER answer_id;

ALTER TABLE reports
  ADD CONSTRAINT fk_reports_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE;
