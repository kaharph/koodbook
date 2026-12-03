-- =====================================================================
-- Real-time direct messaging
-- =====================================================================
-- The conversations / conversation_participants / messages tables already
-- exist (see database.sql). This migration only adds the short-lived
-- tokens a browser uses to authenticate against ws-server.php, so the
-- WebSocket server never needs the PHP session cookie.

CREATE TABLE IF NOT EXISTS ws_tokens (
  token CHAR(64) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ws_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_ws_tokens_expiry (expires_at)
) ENGINE=InnoDB;
