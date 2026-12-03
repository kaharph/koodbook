-- Replies and deleting your own messages.
-- deleted_at marks a message removed by its sender; its body and attachment
-- metadata are cleared at the same time, so the row only keeps its place in
-- the thread (and any replies that quoted it).
ALTER TABLE messages
  ADD COLUMN reply_to_id BIGINT UNSIGNED NULL AFTER sender_id,
  ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER created_at,
  ADD CONSTRAINT fk_messages_reply FOREIGN KEY (reply_to_id) REFERENCES messages(id) ON DELETE SET NULL;
