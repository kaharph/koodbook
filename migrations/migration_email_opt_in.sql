-- Activity email is opt-in: new accounts start with it off, and accounts that
-- never chose a preference are switched off too. Anyone who wants emails turns
-- them on in Settings → Notifications.
ALTER TABLE users
  MODIFY COLUMN email_notifications TINYINT(1) NOT NULL DEFAULT 0;

UPDATE users SET email_notifications = 0;
