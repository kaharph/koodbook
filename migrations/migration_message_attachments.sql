-- Chat attachments: file, photo and video uploads in direct messages and rooms.
-- attachment_path already exists; these columns keep the original name, type
-- and size so the thread can render and download the file.

ALTER TABLE messages
  ADD COLUMN attachment_name VARCHAR(255) NULL AFTER attachment_path,
  ADD COLUMN attachment_mime VARCHAR(100) NULL AFTER attachment_name,
  ADD COLUMN attachment_size INT UNSIGNED NULL AFTER attachment_mime;
