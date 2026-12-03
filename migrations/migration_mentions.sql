-- @mentions in posts, comments and answers get their own notification type,
-- so the notification centre can label and filter them on their own.
ALTER TABLE notifications
  MODIFY COLUMN type ENUM('like','comment','reply','follow','answer','answer_accepted','room_invite','mention') NOT NULL;
