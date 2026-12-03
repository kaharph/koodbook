-- Client id per sent message, so a retried send cannot be stored twice.
-- The browser gives every composer send an id; the socket echo and the HTTP
-- fallback both carry it, and the unique key lets the server return the
-- message it already stored instead of inserting a duplicate. MySQL allows
-- repeated NULLs, so messages without an id are unaffected.
-- Apply once: mysql -u root socialhub < migrations/migration_message_client_id.sql
ALTER TABLE messages
  ADD COLUMN client_id VARCHAR(64) NULL AFTER sender_id,
  ADD UNIQUE KEY uniq_messages_sender_client (sender_id, client_id);
