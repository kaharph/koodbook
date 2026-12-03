-- =====================================================================
-- Project Rooms
-- =====================================================================
-- A project showcase can have one dedicated group conversation. The unique
-- project_id makes "one room per project" a database guarantee.

ALTER TABLE conversations
  ADD COLUMN project_id BIGINT UNSIGNED NULL AFTER id,
  ADD UNIQUE KEY uq_conversations_project (project_id),
  ADD CONSTRAINT fk_conversations_project FOREIGN KEY (project_id) REFERENCES posts(id) ON DELETE CASCADE;
