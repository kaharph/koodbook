-- =====================================================================
-- Group chats
-- =====================================================================
-- Direct conversations and project rooms leave title NULL. A non-NULL title
-- marks a general group chat that lives in the Messages inbox.

ALTER TABLE conversations
  ADD COLUMN title VARCHAR(120) NULL AFTER project_id;