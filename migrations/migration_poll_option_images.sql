-- Poll option images: one optional picture per option, stored like other
-- uploads (validated type and size, random file name). Apply once:
--   mysql -h HOST -P PORT -u USER -p DATABASE < migrations/migration_poll_option_images.sql

ALTER TABLE poll_options
  ADD COLUMN image_path VARCHAR(255) NULL AFTER option_text;
