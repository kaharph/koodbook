-- Reaction emoji must be compared byte-for-byte. utf8mb4_unicode_ci gives some
-- different emoji equal weights, so GROUP BY emoji merged them (e.g. 👍 and 😂
-- counted as one reaction). Binary collation keeps every distinct emoji its own
-- chip and count, for comments/replies and chat messages alike.
ALTER TABLE comment_reactions
  MODIFY emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;

ALTER TABLE message_reactions
  MODIFY emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
