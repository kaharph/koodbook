-- =====================================================================
-- Pinned posts and comments
-- =====================================================================
-- Post authors and admins can pin a post to the top of the feed. Thread
-- owners and admins can pin comments so they lead their thread.

ALTER TABLE posts
  ADD COLUMN IF NOT EXISTS is_pinned TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility;

ALTER TABLE comments
  ADD COLUMN IF NOT EXISTS is_pinned TINYINT(1) NOT NULL DEFAULT 0 AFTER comment;
