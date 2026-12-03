-- Collapse repeat activity emails: one row per recipient, activity bucket and
-- post records when an email last went out, so repeats inside the window are
-- not mailed again. post_id 0 stands for activity without a post (follows).
CREATE TABLE IF NOT EXISTS notification_emails (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(32) NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_notification_email_slot (recipient_id, kind, post_id),
  CONSTRAINT fk_notification_emails_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
