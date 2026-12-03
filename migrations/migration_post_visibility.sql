-- Per-post visibility: public (everyone), followers (people who follow the
-- author), private (the author only). Existing posts stay public.
ALTER TABLE posts
  ADD COLUMN visibility ENUM('public','followers','private') NOT NULL DEFAULT 'public' AFTER image,
  ADD INDEX idx_posts_visibility (visibility);
