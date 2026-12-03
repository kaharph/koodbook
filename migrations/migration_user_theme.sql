-- =====================================================================
-- Koodbook — per-user theme preference
-- Adds the account-level light/dark choice used by the header toggle and
-- Settings > Profile. Guests keep using the browser's localStorage value.
-- Apply once: mysql -u root socialhub < migrations/migration_user_theme.sql
-- =====================================================================

ALTER TABLE users
  ADD COLUMN theme ENUM('light','dark') NOT NULL DEFAULT 'light' AFTER profile_picture;
