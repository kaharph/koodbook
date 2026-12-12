-- =====================================================================
-- Koodbook — Complete database schema for fresh installations.
-- Database: socialhub   Engine: InnoDB   Charset: utf8mb4
-- =====================================================================

-- CREATE DATABASE IF NOT EXISTS socialhub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE socialhub;

-- =====================================================================
-- Core tables
-- =====================================================================

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  email_verified_at TIMESTAMP NULL DEFAULT NULL,
  bio VARCHAR(250) NULL,
  headline VARCHAR(160) NULL,
  github_url VARCHAR(255) NULL,
  website_url VARCHAR(255) NULL,
  location VARCHAR(120) NULL,
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  profile_picture VARCHAR(255) NULL,
  banner_picture VARCHAR(255) NULL,
  theme ENUM('light','dark') NOT NULL DEFAULT 'light',
  email_notifications TINYINT(1) NOT NULL DEFAULT 0,
  email_notify_likes TINYINT(1) NOT NULL DEFAULT 1,
  email_notify_comments TINYINT(1) NOT NULL DEFAULT 1,
  email_notify_answers TINYINT(1) NOT NULL DEFAULT 1,
  email_notify_follows TINYINT(1) NOT NULL DEFAULT 1,
  email_notify_invites TINYINT(1) NOT NULL DEFAULT 1,
  email_digest TINYINT(1) NOT NULL DEFAULT 0,
  digest_sent_at TIMESTAMP NULL DEFAULT NULL,
  unsubscribe_key CHAR(64) NULL,
  session_version INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FULLTEXT KEY ft_users_search (name, headline, bio)
) ENGINE=InnoDB;

CREATE TABLE categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE posts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  category_id BIGINT UNSIGNED NULL,
  post_type ENUM('discussion','question','snippet','project','poll') NOT NULL DEFAULT 'discussion',
  title VARCHAR(160) NULL,
  content TEXT NOT NULL,
  programming_language VARCHAR(50) NULL,
  code_content MEDIUMTEXT NULL,
  repository_url VARCHAR(255) NULL,
  demo_url VARCHAR(255) NULL,
  poll_ends_at DATETIME NULL,
  accepted_answer_id BIGINT UNSIGNED NULL,
  image VARCHAR(255) NULL,
  visibility ENUM('public','followers','private') NOT NULL DEFAULT 'public',
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_posts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_posts_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
  INDEX idx_posts_created (created_at),
  INDEX idx_posts_user_created (user_id, created_at),
  INDEX idx_posts_category (category_id),
  INDEX idx_posts_type (post_type),
  INDEX idx_posts_visibility (visibility),
  INDEX idx_posts_accepted (accepted_answer_id),
  FULLTEXT KEY ft_posts_search (title, content, code_content)
) ENGINE=InnoDB;

CREATE TABLE post_images (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  image_path VARCHAR(255) NOT NULL,
  position TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_post_images_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  INDEX idx_post_images_post (post_id, position)
) ENGINE=InnoDB;

-- Polls: 2-6 options per poll post, one vote per member (single choice).
CREATE TABLE poll_options (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  option_text VARCHAR(120) NOT NULL,
  image_path VARCHAR(255) NULL,
  position TINYINT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_poll_options_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  INDEX idx_poll_options_post (post_id, position)
) ENGINE=InnoDB;

-- One row per member and poll; voting again replaces option_id (changeable
-- until the poll closes).
CREATE TABLE poll_votes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  option_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_poll_vote (post_id, user_id),
  CONSTRAINT fk_poll_votes_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_poll_votes_option FOREIGN KEY (option_id) REFERENCES poll_options(id) ON DELETE CASCADE,
  CONSTRAINT fk_poll_votes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_poll_votes_option (option_id)
) ENGINE=InnoDB;

-- One personal feed pin per account; posts.is_pinned is the global admin pin.
CREATE TABLE user_pinned_posts (
  user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_user_pins_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_pins_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  INDEX idx_user_pins_post (post_id)
) ENGINE=InnoDB;

CREATE TABLE comments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  parent_comment_id BIGINT UNSIGNED NULL,
  comment TEXT NOT NULL,
  is_pinned TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_comments_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_comments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_comments_parent FOREIGN KEY (parent_comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  INDEX idx_comments_post_created (post_id, created_at),
  INDEX idx_comments_user (user_id),
  INDEX idx_comments_parent_created (parent_comment_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE likes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_likes_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_likes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY uq_like_user_post (user_id, post_id),
  INDEX idx_likes_post (post_id)
) ENGINE=InnoDB;

CREATE TABLE follows (
  follower_id BIGINT UNSIGNED NOT NULL,
  followed_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, followed_id),
  CONSTRAINT fk_follows_follower FOREIGN KEY (follower_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_follows_followed FOREIGN KEY (followed_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_follows_followed (followed_id)
) ENGINE=InnoDB;

-- =====================================================================
-- Tags & skills
-- =====================================================================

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

CREATE TABLE user_skills (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  skill_name VARCHAR(40) NOT NULL,
  UNIQUE KEY uq_user_skill (user_id, skill_name),
  CONSTRAINT fk_user_skills_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_user_skills_skill (skill_name)
) ENGINE=InnoDB;

-- =====================================================================
-- Q&A system
-- =====================================================================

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

-- Accepted answer FK added after answers table exists
ALTER TABLE posts
  ADD CONSTRAINT fk_posts_accepted_answer FOREIGN KEY (accepted_answer_id)
    REFERENCES answers(id) ON DELETE SET NULL;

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

-- =====================================================================
-- Bookmarks & notifications
-- =====================================================================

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

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  type ENUM('like','comment','reply','follow','answer','answer_accepted','room_invite','mention','welcome','admin_notice') NOT NULL,
  post_id BIGINT UNSIGNED NULL,
  comment_id BIGINT UNSIGNED NULL,
  answer_id BIGINT UNSIGNED NULL,
  -- Free text for system greetings and admin notices (no post to point at).
  message VARCHAR(500) NULL,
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

-- One row per recipient, activity bucket and post records when an activity
-- email last went out, so repeats inside the window are collapsed.
CREATE TABLE notification_emails (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_id BIGINT UNSIGNED NOT NULL,
  kind VARCHAR(32) NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_notification_email_slot (recipient_id, kind, post_id),
  CONSTRAINT fk_notification_emails_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- Moderation
-- =====================================================================

CREATE TABLE moderation_cases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_type ENUM('post','comment','answer','message') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  status ENUM('open','reviewing','resolved','dismissed') NOT NULL DEFAULT 'open',
  assignee_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  resolved_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_cases_assignee FOREIGN KEY (assignee_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_cases_target (target_type, target_id, status),
  INDEX idx_cases_status (status, updated_at),
  INDEX idx_cases_assignee (assignee_id)
) ENGINE=InnoDB;

CREATE TABLE moderation_case_notes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_case_notes_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE CASCADE,
  CONSTRAINT fk_case_notes_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_case_notes_case (case_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE moderation_case_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(40) NOT NULL,
  detail TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_case_events_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE CASCADE,
  CONSTRAINT fk_case_events_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_case_events_case (case_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reporter_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NULL,
  comment_id BIGINT UNSIGNED NULL,
  answer_id BIGINT UNSIGNED NULL,
  message_id BIGINT UNSIGNED NULL,
  reason TEXT NOT NULL,
  status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  case_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_answer FOREIGN KEY (answer_id) REFERENCES answers(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE SET NULL,
  INDEX idx_reports_status (status, created_at),
  INDEX idx_reports_case (case_id)
) ENGINE=InnoDB;

CREATE TABLE moderation_removals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  target_type ENUM('post','comment','answer','message') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  moderator_id BIGINT UNSIGNED NULL,
  reason VARCHAR(500) NULL,
  snapshot LONGTEXT NOT NULL,
  case_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  restored_at TIMESTAMP NULL DEFAULT NULL,
  restored_by BIGINT UNSIGNED NULL,
  CONSTRAINT fk_removals_moderator FOREIGN KEY (moderator_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_removals_restored_by FOREIGN KEY (restored_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_removals_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE SET NULL,
  INDEX idx_removals_target (target_type, target_id),
  INDEX idx_removals_active (restored_at, created_at)
) ENGINE=InnoDB;

-- =====================================================================
-- Email deliverability (added after the first release)
-- =====================================================================

-- Addresses that hard-bounced or complained; sends to them are skipped until an
-- administrator removes the row.
CREATE TABLE email_suppressions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  address VARCHAR(190) NOT NULL,
  reason VARCHAR(190) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_email_suppression (address)
) ENGINE=InnoDB;

-- Transient delivery failures, retried with exponential backoff by
-- retry_email_queue.php.
CREATE TABLE email_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  address VARCHAR(190) NOT NULL,
  subject VARCHAR(255) NOT NULL,
  body MEDIUMTEXT NOT NULL,
  headers MEDIUMTEXT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_error VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_outbox_due (next_attempt_at)
) ENGINE=InnoDB;

-- =====================================================================
-- Migration tracking
-- =====================================================================

CREATE TABLE email_verification_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_email_verification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_email_verification_token (token_hash),
  INDEX idx_email_verification_user (user_id, expires_at)
) ENGINE=InnoDB;

CREATE TABLE password_resets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_password_reset_token (token_hash),
  INDEX idx_password_reset_user (user_id, expires_at)
) ENGINE=InnoDB;

CREATE TABLE email_change_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  new_email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at TIMESTAMP NULL DEFAULT NULL,
  CONSTRAINT fk_email_change_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_email_change_token (token_hash),
  INDEX idx_email_change_user (user_id, expires_at)
) ENGINE=InnoDB;

CREATE TABLE rate_limits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bucket CHAR(64) NOT NULL,
  action VARCHAR(40) NOT NULL,
  occurred_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_rate_limit_bucket (bucket, action, occurred_at)
) ENGINE=InnoDB;

CREATE TABLE schema_migrations (
  migration_name VARCHAR(190) NOT NULL PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- =====================================================================
-- Tag following (added after the first release; needed by the feed)
-- =====================================================================

CREATE TABLE tag_follows (
  user_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, tag_id),
  KEY idx_tag_follows_tag (tag_id),
  CONSTRAINT fk_tag_follows_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_tag_follows_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- Seed data
-- =====================================================================

INSERT IGNORE INTO categories (category_name) VALUES
('General'), ('Technology'), ('Lifestyle'), ('Education'),
('Entertainment'), ('News'), ('Sports');

INSERT IGNORE INTO tags (name, slug) VALUES
('PHP','php'), ('JavaScript','javascript'), ('Python','python'),
('Java','java'), ('C++','cpp'), ('MySQL','mysql'), ('HTML','html'),
('CSS','css'), ('Laravel','laravel'), ('React','react'),
('Node.js','nodejs'), ('Linux','linux'), ('Git','git'),
('Cybersecurity','cybersecurity'), ('Web Development','web-development'),
('Artificial Intelligence','artificial-intelligence'), ('Database','database'),
('Programming Help','programming-help');

-- Messenger: 1:1 chats have no project_id; project team rooms link one project.
CREATE TABLE conversations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id BIGINT UNSIGNED NULL,
  title VARCHAR(120) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_conversations_project (project_id),
  CONSTRAINT fk_conversations_project FOREIGN KEY (project_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE conversation_participants (
  conversation_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  -- Named group chats have chat admins who can promote or remove members.
  role ENUM('member','admin') NOT NULL DEFAULT 'member',
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_read_at TIMESTAMP NULL,
  last_read_message_id BIGINT UNSIGNED NULL,
  PRIMARY KEY (conversation_id, user_id),
  FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_participants_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE room_invites (
  conversation_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  invited_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (conversation_id, user_id),
  FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_room_invites_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  conversation_id BIGINT UNSIGNED NOT NULL,
  sender_id BIGINT UNSIGNED NOT NULL,
  client_id VARCHAR(64) NULL,
  reply_to_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  attachment_path VARCHAR(255) NULL,
  attachment_name VARCHAR(255) NULL,
  attachment_mime VARCHAR(100) NULL,
  attachment_size INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at TIMESTAMP NULL DEFAULT NULL,
  FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
  FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (reply_to_id) REFERENCES messages(id) ON DELETE SET NULL,
  UNIQUE KEY uniq_messages_sender_client (sender_id, client_id),
  INDEX idx_messages_conversation_created (conversation_id, created_at)
) ENGINE=InnoDB;

-- Reports can point at a chat message, but messages is created further down
-- this file; the foreign key is added here, like fk_posts_accepted_answer, so a
-- fresh import does not fail on a forward reference.
ALTER TABLE reports
  ADD CONSTRAINT fk_reports_message FOREIGN KEY (message_id)
    REFERENCES messages(id) ON DELETE CASCADE;

CREATE TABLE comment_likes (
  comment_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (comment_id, user_id),
  FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_comment_likes_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE comment_reactions (
  comment_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (comment_id, user_id),
  FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_comment_reactions_emoji (comment_id, emoji)
) ENGINE=InnoDB;

CREATE TABLE message_reactions (
  message_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (message_id, user_id),
  FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_message_reactions_emoji (message_id, emoji)
) ENGINE=InnoDB;

-- Files after the first on a chat message (that first file stays in messages).
CREATE TABLE message_attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id BIGINT UNSIGNED NOT NULL,
  path VARCHAR(255) NOT NULL,
  name VARCHAR(255) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  size INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
  INDEX idx_message_attachments_message (message_id, id)
) ENGINE=InnoDB;
-- =====================================================================
-- Real-time direct messaging (WebSocket auth tokens)
-- =====================================================================

CREATE TABLE ws_tokens (
  token CHAR(64) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ws_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_ws_tokens_expiry (expires_at)
) ENGINE=InnoDB;
