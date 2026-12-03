-- =====================================================================
-- Project room invites
-- =====================================================================
-- Rooms no longer accept open joins. The project owner invites specific
-- people; the row disappears when the invite is accepted or cancelled.

CREATE TABLE IF NOT EXISTS room_invites (
  conversation_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  invited_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (conversation_id, user_id),
  FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_room_invites_user (user_id)
) ENGINE=InnoDB;
