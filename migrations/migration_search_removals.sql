-- =====================================================================
-- Search and reversible moderation
-- =====================================================================
-- Full-text indexes for ranked discovery and an audit table that keeps a
-- JSON snapshot of removed content so moderators can restore it.

ALTER TABLE posts
  ADD FULLTEXT KEY ft_posts_search (title, content, code_content);

ALTER TABLE users
  ADD FULLTEXT KEY ft_users_search (name, headline, bio);

CREATE TABLE IF NOT EXISTS moderation_removals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_type ENUM('post','comment','answer','message') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  moderator_id BIGINT UNSIGNED NULL,
  reason VARCHAR(500) NULL,
  snapshot LONGTEXT NOT NULL,
  case_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  restored_at TIMESTAMP NULL DEFAULT NULL,
  restored_by BIGINT UNSIGNED NULL,
  CONSTRAINT fk_removals_moderator FOREIGN KEY (moderator_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_removals_restored_by FOREIGN KEY (restored_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_removals_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE SET NULL,
  INDEX idx_removals_target (target_type, target_id),
  INDEX idx_removals_active (restored_at, created_at)
) ENGINE=InnoDB;
