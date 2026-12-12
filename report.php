<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();

$type = (string)($_POST['type'] ?? $_GET['type'] ?? 'post');
$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if (!in_array($type, ['post', 'comment', 'answer', 'message'], true) || $id <= 0) {
    flash('That content could not be reported.', 'error');
    redirect('index.php');
}

// Load the reported content plus the post its report belongs to.
$targetSql = match ($type) {
    'post' => 'SELECT p.id, p.user_id, p.title, p.content, p.visibility, NULL AS parent_post_id FROM posts p WHERE p.id = ?',
    'comment' => 'SELECT c.id, c.user_id, NULL AS title, c.comment AS content, NULL AS visibility, c.post_id AS parent_post_id FROM comments c WHERE c.id = ?',
    'answer' => 'SELECT a.id, a.user_id, NULL AS title, a.body AS content, NULL AS visibility, a.question_post_id AS parent_post_id FROM answers a WHERE a.id = ?',
    'message' => 'SELECT m.id, m.sender_id AS user_id, NULL AS title, m.body AS content, NULL AS visibility, NULL AS parent_post_id, m.conversation_id FROM messages m WHERE m.id = ?',
};
$targetStmt = $pdo->prepare($targetSql);
$targetStmt->execute([$id]);
$target = $targetStmt->fetch();

if (!$target) {
    http_response_code(404);
    exit('The content you tried to report no longer exists.');
}
if ($type === 'post' && !can_view_post($pdo, $target, $user)) {
    http_response_code(404);
    exit('The content you tried to report no longer exists.');
}
// A comment or answer on a post the viewer cannot see must not be reportable either.
if ($type !== 'post' && !empty($target['parent_post_id'])) {
    $parentStmt = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id = ?');
    $parentStmt->execute([(int)$target['parent_post_id']]);
    $parentPost = $parentStmt->fetch();
    if (!$parentPost || !can_view_post($pdo, $parentPost, $user)) {
        http_response_code(404);
        exit('The content you tried to report no longer exists.');
    }
}

// Members can report any message in their thread. Everyone else can report
// the one message the project page previews, since that is all they can see.
$conversation = null;
$messageMember = false;
if ($type === 'message') {
    $convStmt = $pdo->prepare('SELECT project_id FROM conversations WHERE id = ?');
    $convStmt->execute([(int)$target['conversation_id']]);
    $conversation = $convStmt->fetch() ?: null;

    $member = $pdo->prepare('SELECT 1 FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $member->execute([(int)$target['conversation_id'], (int)$user['id']]);
    $messageMember = (bool)$member->fetchColumn();

    if (!$messageMember) {
        $previewProject = null;
        if ($conversation && !empty($conversation['project_id'])) {
            $projStmt = $pdo->prepare("SELECT id, user_id, visibility FROM posts WHERE id = ? AND post_type = 'project'");
            $projStmt->execute([(int)$conversation['project_id']]);
            $previewProject = $projStmt->fetch() ?: null;
        }
        $latestStmt = $pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id = ?');
        $latestStmt->execute([(int)$target['conversation_id']]);
        $isPreviewed = (int)$latestStmt->fetchColumn() === $id;
        if (!$previewProject || !can_view_post($pdo, $previewProject, $user) || !$isPreviewed) {
            http_response_code(404);
            exit('The content you tried to report no longer exists.');
        }
    }
}

// Where to send the reporter afterwards: back to the page they came from.
$returnTo = safe_return_path($_POST['return_to'] ?? $_GET['return'] ?? '', '');
if ($returnTo === '') {
    $returnTo = match ($type) {
        'comment' => $target['parent_post_id'] ? 'post.php?id=' . (int)$target['parent_post_id'] . '#comment-' . (int)$target['id'] : 'index.php',
        'answer' => $target['parent_post_id'] ? 'post.php?id=' . (int)$target['parent_post_id'] . '#answer-' . (int)$target['id'] : 'index.php',
        'message' => $conversation && !empty($conversation['project_id'])
            ? ($messageMember ? 'room.php?id=' : 'project.php?id=') . (int)$conversation['project_id']
            : 'messages.php?with=' . (int)$target['user_id'],
        default => 'post.php?id=' . (int)$target['id'],
    };
}

$isOwner = (int)$target['user_id'] === (int)$user['id'];
$reasons = [
    'Spam or advertising',
    'Harassment or bullying',
    'Hate speech',
    'Misinformation',
    'Off-topic or low quality',
    'Other',
];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_attempt($pdo, 'report', 10, 3600, 'user:' . $user['id'])) {
        flash(rate_limit_message('report'), 'error');
        redirect($returnTo);
    }
    $reason = (string)($_POST['reason'] ?? '');
    $details = trim((string)($_POST['details'] ?? ''));

    if ($isOwner) {
        $error = 'You cannot report your own content.';
    } elseif (!in_array($reason, $reasons, true)) {
        $error = 'Choose a reason for the report.';
    } elseif (has_styled_text($details)) {
        $error = STYLED_TEXT_MESSAGE;
    } elseif (mb_strlen($details) > 1000) {
        $error = 'Keep the details under 1000 characters.';
    } else {
        // One open report per person per piece of content.
        $dupe = $pdo->prepare("SELECT 1 FROM reports WHERE reporter_id = ? AND status = 'open'
            AND post_id <=> ? AND comment_id <=> ? AND answer_id <=> ? AND message_id <=> ? LIMIT 1");
        $dupe->execute([
            (int)$user['id'],
            $type === 'post' ? $id : null,
            $type === 'comment' ? $id : null,
            $type === 'answer' ? $id : null,
            $type === 'message' ? $id : null,
        ]);
        if ($dupe->fetchColumn()) {
            flash('You already have an open report for this content. Our moderators are on it.', 'error');
            redirect($returnTo);
        }

        $message = $details === '' ? $reason : $reason . ' — ' . $details;
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO reports (reporter_id, post_id, comment_id, answer_id, message_id, reason) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([
                (int)$user['id'],
                $type === 'post' ? $id : null,
                $type === 'comment' ? $id : null,
                $type === 'answer' ? $id : null,
                $type === 'message' ? $id : null,
                $message,
            ]);
            moderation_case_for_report($pdo, $type, $id, (int)$pdo->lastInsertId(), (int)$user['id'], $message);
            // A pile-up of reports hides a post before a moderator gets to it.
            if ($type === 'post') maybe_auto_hide_post($pdo, $id);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        flash('Thanks — your report was sent to the moderators.');
        redirect($returnTo);
    }
}

$pageTitle = 'Report content';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <div class="feed-heading"><h2>Report <?= e($type) ?></h2></div>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <div class="card">
        <div class="report-target">
            <strong><?= e($target['title'] ?: 'Reported ' . $type) ?></strong>
            <p><?= e(mb_substr((string)$target['content'], 0, 280)) ?><?= mb_strlen((string)$target['content']) > 280 ? '…' : '' ?></p>
        </div>
        <?php if ($isOwner): ?>
            <p class="muted">You cannot report your own content. Use the edit or delete options instead.</p>
            <a class="button button-secondary" href="<?= e(url($returnTo)) ?>">Go back</a>
        <?php else: ?>
        <form class="report-form" action="<?= e(url('report.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="type" value="<?= e($type) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
            <label>Why are you reporting this?
                <select name="reason" required>
                    <option value="">Select a reason…</option>
                    <?php foreach ($reasons as $reason): ?>
                        <option value="<?= e($reason) ?>"<?= ($_POST['reason'] ?? '') === $reason ? ' selected' : '' ?>><?= e($reason) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Details (optional)
                <textarea name="details" maxlength="1000" placeholder="Add anything that helps the moderators understand the problem…"><?= e((string)($_POST['details'] ?? '')) ?></textarea>
            </label>
            <div class="report-actions">
                <button class="button" type="submit">Submit report</button>
                <a class="button button-secondary" href="<?= e(url($returnTo)) ?>">Cancel</a>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
