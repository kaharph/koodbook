-- =====================================================================
-- Personal post pins
-- =====================================================================
-- A normal user's pin is private: one of their own posts is lifted to the top
-- of their own feed. Administrators keep the global posts.is_pinned column,
-- which every visitor sees. The primary key on user_id enforces one pin each.

CREATE TABLE IF NOT EXISTS user_pinned_posts (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_pins_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_pins_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  INDEX idx_user_pins_post (post_id)
) ENGINE=InnoDB;
