-- Polls: posts gain a poll type and an optional end date, with 2-6 options and
-- one vote per member. Apply once to an existing database:
--   mysql -h HOST -P PORT -u USER -p DATABASE < migrations/migration_polls.sql

ALTER TABLE posts
  MODIFY post_type ENUM('discussion','question','snippet','project','poll') NOT NULL DEFAULT 'discussion';

ALTER TABLE posts
  ADD COLUMN poll_ends_at DATETIME NULL AFTER demo_url;

CREATE TABLE IF NOT EXISTS poll_options (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  option_text VARCHAR(120) NOT NULL,
  position TINYINT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_poll_options_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  INDEX idx_poll_options_post (post_id, position)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS poll_votes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  option_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_poll_vote (post_id, user_id),
  CONSTRAINT fk_poll_votes_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_poll_votes_option FOREIGN KEY (option_id) REFERENCES poll_options(id) ON DELETE CASCADE,
  CONSTRAINT fk_poll_votes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_poll_votes_option (option_id)
) ENGINE=InnoDB;
