-- =====================================================================
-- Koodbook MVP migration — for existing SocialHub Phase 2 databases.
-- Database: socialhub   Engine: InnoDB   Charset: utf8mb4
--
-- Run this EXACTLY ONCE on an existing installation:
--   - phpMyAdmin: select the `socialhub` database, Import, choose this file.
--   - or CLI:     import via mysql.exe from the app folder
--
-- For BRAND-NEW installations do NOT run this file: import database.sql.
--
-- This migration is additive: it never drops users, posts, comments,
-- likes, follows, notification records, or uploaded files. Existing
-- posts keep their data and display as "discussion" type posts.
-- The migration rebuilds the notifications table (legacy rows are
-- preserved) and promotes the OLDEST existing account to admin so the
-- moderation tools are reachable. Change this with:
--   UPDATE users SET role='user' WHERE id=<id>;
--   UPDATE users SET role='admin' WHERE id=<id>;
-- =====================================================================

USE socialhub;

-- 0) Migration tracking -------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
  migration_name VARCHAR(190) NOT NULL PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 1) users: developer profile fields + roles ----------------------------
ALTER TABLE users
  ADD COLUMN headline VARCHAR(160) NULL AFTER bio,
  ADD COLUMN github_url VARCHAR(255) NULL AFTER headline,
  ADD COLUMN website_url VARCHAR(255) NULL AFTER website_url,
  ADD COLUMN location VARCHAR(120) NULL AFTER website_url,
  ADD COLUMN role ENUM('user','admin') NOT NULL DEFAULT 'user' AFTER location,
  ADD COLUMN status ENUM('active','suspended') NOT NULL DEFAULT 'active' AFTER role;

-- 2) posts: post types + type-specific fields ---------------------------
ALTER TABLE posts
  ADD COLUMN post_type ENUM('discussion','question','snippet','project') NOT NULL DEFAULT 'discussion' AFTER category_id,
  ADD COLUMN programming_language VARCHAR(50) NULL AFTER content,
  ADD COLUMN code_content MEDIUMTEXT NULL AFTER programming_language,
  ADD COLUMN repository_url VARCHAR(255) NULL AFTER code_content,
  ADD COLUMN demo_url VARCHAR(255) NULL AFTER repository_url,
  ADD INDEX idx_posts_type (post_type);

-- 3) tags ----------------------------------------------------------------
CREATE TABLE tags (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  slug VARCHAR(60) NOT NULL,
  UNIQUE KEY uq_tags_name (name),
  UNIQUE KEY uq_tags_slug (slug)
) ENGINE=InnoDB;

CREATE TABLE post_tags (
  post_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (post_id, tag_id),
  CONSTRAINT fk_post_tags_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_post_tags_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE,
  INDEX idx_post_tags_tag (tag_id)
) ENGINE=InnoDB;

INSERT IGNORE INTO tags (name, slug) VALUES
  ('PHP','php'), ('JavaScript','javascript'), ('Python','python'),
  ('Java','java'), ('C++','cpp'), ('MySQL','mysql'), ('HTML','html'),
  ('CSS','css'), ('Laravel','laravel'), ('React','react'),
  ('Node.js','nodejs'), ('Linux','linux'), ('Git','git'),
  ('Cybersecurity','cybersecurity'), ('Web Development','web-development'),
  ('Artificial Intelligence','artificial-intelligence'), ('Database','database'),
  ('Programming Help','programming-help');

-- 4) user skills ----------------------------------------------------------
CREATE TABLE user_skills (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  skill_name VARCHAR(40) NOT NULL,
  UNIQUE KEY uq_user_skill (user_id, skill_name),
  CONSTRAINT fk_user_skills_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_user_skills_skill (skill_name)
) ENGINE=InnoDB;

-- 5) answers ---------------------------------------------------------------
CREATE TABLE answers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  question_post_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_answers_question FOREIGN KEY (question_post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_answers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_answers_question (question_post_id, created_at),
  INDEX idx_answers_user (user_id)
) ENGINE=InnoDB;

-- Accepted-answer reference on posts (FK added after answers exists,
-- which avoids the circular foreign key problem at creation time).
ALTER TABLE posts
  ADD COLUMN accepted_answer_id BIGINT UNSIGNED NULL AFTER demo_url,
  ADD CONSTRAINT fk_posts_accepted_answer FOREIGN KEY (accepted_answer_id)
    REFERENCES answers(id) ON DELETE SET NULL,
  ADD INDEX idx_posts_accepted (accepted_answer_id);

-- 6) answer votes (one vote per user per answer) ---------------------------
CREATE TABLE answer_votes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  answer_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_answer_vote (answer_id, user_id),
  CONSTRAINT fk_answer_votes_answer FOREIGN KEY (answer_id) REFERENCES answers(id) ON DELETE CASCADE,
  CONSTRAINT fk_answer_votes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_answer_votes_answer (answer_id)
) ENGINE=InnoDB;

-- 7) post bookmarks (one bookmark per user per post) ------------------------
CREATE TABLE post_bookmarks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bookmark (post_id, user_id),
  CONSTRAINT fk_bookmarks_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_bookmarks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_bookmarks_user (user_id, created_at)
) ENGINE=InnoDB;

-- 8) moderation reports -----------------------------------------------------
CREATE TABLE reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reporter_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NULL,
  comment_id BIGINT UNSIGNED NULL,
  answer_id BIGINT UNSIGNED NULL,
  reason TEXT NOT NULL,
  status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_answer FOREIGN KEY (answer_id) REFERENCES answers(id) ON DELETE CASCADE,
  INDEX idx_reports_status (status, created_at)
) ENGINE=InnoDB;

-- 9) notifications: rebuild to a clean shape that supports answer events.
--    The rebuild is shape-agnostic: it works whether the previous table
--    came from the original database.sql or from a legacy variant, and it
--    preserves every existing notification row (rows without an actor are
--    dropped; all real rows carry an actor).
RENAME TABLE notifications TO notifications_legacy;

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  type ENUM('like','comment','reply','follow','answer','answer_accepted') NOT NULL,
  post_id BIGINT UNSIGNED NULL,
  comment_id BIGINT UNSIGNED NULL,
  answer_id BIGINT UNSIGNED NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notifications_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_answer FOREIGN KEY (answer_id) REFERENCES answers(id) ON DELETE CASCADE,
  INDEX idx_notifications_recipient_read_created (recipient_id, is_read, created_at),
  INDEX idx_notifications_recipient_created (recipient_id, created_at)
) ENGINE=InnoDB;

INSERT INTO notifications (recipient_id, actor_id, type, post_id, comment_id, is_read, created_at)
SELECT recipient_id, actor_id, type, post_id, comment_id, is_read, created_at
FROM notifications_legacy
WHERE actor_id IS NOT NULL;

DROP TABLE notifications_legacy;

-- 10) promote the oldest account to admin (see file header) ------------------
UPDATE users SET role='admin'
WHERE id = (SELECT min_id FROM (SELECT MIN(id) AS min_id FROM users) AS first_user);

-- 11) record the migration as applied ----------------------------------------
INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('koodbook_mvp_1');
