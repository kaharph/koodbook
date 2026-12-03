-- Profile header ("banner") image, stored next to profile_picture.
-- Recommended source is 1500x500 (3:1); uploads are capped and resized by
-- store_uploaded_image() like every other image.
ALTER TABLE users
  ADD COLUMN banner_picture VARCHAR(255) NULL AFTER profile_picture;
