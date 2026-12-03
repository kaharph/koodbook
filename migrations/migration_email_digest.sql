-- Daily digest: accounts that pick it get one summary email instead of a
-- message per event. digest_sent_at is the cut-off for the next digest.
ALTER TABLE users
  ADD COLUMN email_digest TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN digest_sent_at TIMESTAMP NULL DEFAULT NULL;
