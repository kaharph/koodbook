-- =====================================================================
-- Email deliverability: bounce suppression and delivery retries
-- =====================================================================

-- Addresses that hard-bounced or complained. Every future send is skipped
-- until the row is removed by an administrator.
CREATE TABLE IF NOT EXISTS email_suppressions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  address VARCHAR(190) NOT NULL,
  reason VARCHAR(190) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_email_suppression (address)
) ENGINE=InnoDB;

-- Transient delivery failures, retried with exponential backoff by
-- retry_email_queue.php. Rows are removed once delivered, suppressed, or out
-- of attempts.
CREATE TABLE IF NOT EXISTS email_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  address VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  headers MEDIUMTEXT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_error VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_outbox_due (next_attempt_at)
) ENGINE=InnoDB;
