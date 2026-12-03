-- =====================================================================
-- Message read cursor
-- =====================================================================
-- last_read_at only has second resolution, so a message sent in the same
-- second as a read could be missed. Unread counts now compare message ids.

ALTER TABLE conversation_participants
  ADD COLUMN IF NOT EXISTS last_read_message_id BIGINT UNSIGNED NULL AFTER last_read_at;

-- Backfill the cursor from the old timestamp so existing chats don't suddenly
-- show every past message as unread.
UPDATE conversation_participants cp
SET last_read_message_id = (
  SELECT COALESCE(MAX(m.id), 0) FROM messages m
  WHERE m.conversation_id = cp.conversation_id AND m.created_at <= cp.last_read_at
)
WHERE cp.last_read_at IS NOT NULL AND cp.last_read_message_id IS NULL;
