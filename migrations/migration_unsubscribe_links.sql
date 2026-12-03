-- Per-account key used to sign unsubscribe links in activity emails. It never
-- leaves the server, so a link cannot be forged or reused for another account.
ALTER TABLE users
  ADD COLUMN unsubscribe_key CHAR(64) NULL;
