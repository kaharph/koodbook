-- System notifications (welcome greetings, admin notices) have no post to
-- point at, so they carry their own short message.
ALTER TABLE notifications
  MODIFY COLUMN type ENUM('like','comment','reply','follow','answer','answer_accepted','room_invite','mention','welcome','admin_notice') NOT NULL,
  ADD COLUMN message VARCHAR(500) NULL AFTER answer_id;
