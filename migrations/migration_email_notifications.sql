-- Email notifications: one master switch plus one column per activity bucket.
-- Everything defaults to on, so existing accounts keep receiving email until
-- they turn it off in Settings → Notifications.
ALTER TABLE users
  ADD COLUMN email_notifications TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN email_notify_likes TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN email_notify_comments TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN email_notify_answers TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN email_notify_follows TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN email_notify_invites TINYINT(1) NOT NULL DEFAULT 1;
