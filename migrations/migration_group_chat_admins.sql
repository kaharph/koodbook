-- Group chats gain chat admins who can promote members or remove them.
-- The creator of each existing named group becomes its first chat admin.
ALTER TABLE conversation_participants
  ADD COLUMN role ENUM('member','admin') NOT NULL DEFAULT 'member' AFTER user_id;

UPDATE conversation_participants cp
JOIN (
  SELECT conversation_id, MIN(joined_at) AS first_joined
  FROM conversation_participants
  GROUP BY conversation_id
) firsts ON firsts.conversation_id = cp.conversation_id AND cp.joined_at = firsts.first_joined
JOIN conversations c ON c.id = cp.conversation_id AND c.project_id IS NULL AND c.title IS NOT NULL
SET cp.role = 'admin';
