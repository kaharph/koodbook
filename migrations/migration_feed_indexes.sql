-- =====================================================================
-- Feed indexes
-- =====================================================================

-- The public feed filters on visibility and orders by pinned then recency, so
-- a matching composite index serves the filter and the sort together instead
-- of filtering on visibility and filesorting every row.
ALTER TABLE posts
  ADD INDEX idx_posts_visibility_pinned_created (visibility, is_pinned, created_at);

-- Tag, category and search feeds filter on visibility and order by recency.
ALTER TABLE posts
  ADD INDEX idx_posts_visibility_created (visibility, created_at);
