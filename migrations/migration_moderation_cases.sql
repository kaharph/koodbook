-- =====================================================================
-- Moderation cases
-- =====================================================================
-- Reports on the same piece of content now collect into one case with a
-- status, an assignee, internal notes and an audit timeline. Existing
-- reports are grouped by target and backfilled into cases.

CREATE TABLE IF NOT EXISTS moderation_cases (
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

CREATE TABLE IF NOT EXISTS moderation_case_notes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_case_notes_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE CASCADE,
  CONSTRAINT fk_case_notes_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_case_notes_case (case_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS moderation_case_events (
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

ALTER TABLE reports
  ADD COLUMN IF NOT EXISTS case_id BIGINT UNSIGNED NULL AFTER status;

ALTER TABLE reports
  ADD INDEX idx_reports_case (case_id);

ALTER TABLE reports
  ADD CONSTRAINT fk_reports_case FOREIGN KEY (case_id) REFERENCES moderation_cases(id) ON DELETE SET NULL;

-- One case per target for the existing reports. Status follows the most
-- severe existing report status: open wins, then resolved, then dismissed.
INSERT INTO moderation_cases (target_type, target_id, status, created_at, updated_at, resolved_at)
SELECT
  CASE
    WHEN post_id IS NOT NULL THEN 'post'
    WHEN comment_id IS NOT NULL THEN 'comment'
    WHEN answer_id IS NOT NULL THEN 'answer'
    ELSE 'message'
  END,
  COALESCE(post_id, comment_id, answer_id, message_id),
  CASE
    WHEN SUM(status = 'open') > 0 THEN 'open'
    WHEN SUM(status = 'resolved') > 0 THEN 'resolved'
    ELSE 'dismissed'
  END,
  MIN(created_at),
  MAX(created_at),
  CASE WHEN SUM(status = 'open') = 0 THEN MAX(created_at) ELSE NULL END
FROM reports
WHERE COALESCE(post_id, comment_id, answer_id, message_id) IS NOT NULL
GROUP BY post_id, comment_id, answer_id, message_id;

UPDATE reports r
JOIN moderation_cases c
  ON c.target_type = CASE
       WHEN r.post_id IS NOT NULL THEN 'post'
       WHEN r.comment_id IS NOT NULL THEN 'comment'
       WHEN r.answer_id IS NOT NULL THEN 'answer'
       ELSE 'message'
     END
 AND c.target_id = COALESCE(r.post_id, r.comment_id, r.answer_id, r.message_id)
SET r.case_id = c.id
WHERE r.case_id IS NULL;

INSERT INTO moderation_case_events (case_id, actor_id, event_type, detail, created_at)
SELECT id, NULL, 'created', CONCAT('Case opened from existing reports for ', target_type, ' #', target_id, '.'), created_at
FROM moderation_cases c
WHERE NOT EXISTS (SELECT 1 FROM moderation_case_events e WHERE e.case_id = c.id);

INSERT INTO moderation_case_events (case_id, actor_id, event_type, detail, created_at)
SELECT r.case_id, r.reporter_id, 'report_added', CONCAT('Report #', r.id, ' filed: ', LEFT(r.reason, 300)), r.created_at
FROM reports r
WHERE r.case_id IS NOT NULL;
