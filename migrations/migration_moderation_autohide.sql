-- =====================================================================
-- Automatic hiding of heavily reported posts
-- =====================================================================

-- While hidden, a post is stored as visibility='private' so every existing
-- feed and permission check already leaves it out. auto_hidden_from remembers
-- the original visibility for a dismissal.
ALTER TABLE posts
  ADD COLUMN auto_hidden_at TIMESTAMP NULL DEFAULT NULL;

ALTER TABLE posts
  ADD COLUMN auto_hidden_from ENUM('public', 'followers', 'private') NULL DEFAULT NULL;
