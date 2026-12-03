-- =====================================================================
-- Project room invite notifications
-- =====================================================================
-- type 'room_invite' links to the project room through notifications.post_id
-- (the project showcase post), so the usual cascade rules still apply.

ALTER TABLE notifications
  MODIFY type ENUM('like','comment','reply','follow','answer','answer_accepted','room_invite') NOT NULL;
