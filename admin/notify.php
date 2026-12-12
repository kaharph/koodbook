<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Notify Users';

$q = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $message = trim((string)($_POST['message'] ?? ''));
    $everyone = ($_POST['audience'] ?? '') === 'all';
    $recipientId = (int)($_POST['user_id'] ?? 0);
    if (has_styled_text($message)) {
        flash(STYLED_TEXT_MESSAGE, 'error');
        redirect('admin/notify.php');
    }
    if ($message === '' || mb_strlen($message) > 500) {
        flash('Write a notification of 1 to 500 characters.', 'error');
        redirect('admin/notify.php');
    }
    if (!$everyone && $recipientId <= 0) {
        flash('Choose who should receive the notification.', 'error');
        redirect('admin/notify.php');
    }
    $sent = send_admin_notice($pdo, (int)$user['id'], $message, $everyone ? null : $recipientId);
    if ($sent > 0) {
        flash('Notification sent to ' . $sent . ' user' . ($sent === 1 ? '.' : 's.'));
    } else {
        flash('No notification was sent. That account is you or is not active.', 'error');
    }
    redirect('admin/notify.php');
}

$where = "status = 'active'";
$params = [];
if ($q !== '') {
    $where .= ' AND (name LIKE ? OR email LIKE ?)';
    $params = ['%' . $q . '%', '%' . $q . '%'];
}
$listStmt = $pdo->prepare("SELECT id, name, email FROM users WHERE $where ORDER BY name LIMIT 200");
$listStmt->execute($params);
$recipients = $listStmt->fetchAll();

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/notify.php'); ?>
    <h1>Notify users</h1>
    <p style="margin:0 0 16px;color:var(--muted);">Send a one-off notification to one person or to every active account. It appears in their notification centre with your name on it.</p>

    <form method="get" style="display:flex;gap:8px;margin:0 0 16px;flex-wrap:wrap;">
        <input class="search-field" type="search" name="q" placeholder="Search name or email" value="<?= e($q) ?>" style="flex:1;min-width:200px;">
        <button class="button" type="submit">Search</button>
    </form>

    <form class="card report-form" method="post" style="padding:20px;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label>Send to
            <select name="user_id">
                <option value="">Choose a user…</option>
                <?php foreach ($recipients as $recipient): ?>
                    <option value="<?= (int)$recipient['id'] ?>"><?= e($recipient['name']) ?> (<?= e($recipient['email']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if (!$recipients): ?><p class="muted" style="margin:0;">No active users match that search.</p><?php endif; ?>
        <label style="display:flex;align-items:center;gap:8px;font-weight:400;">
            <input type="checkbox" name="audience" value="all" style="width:auto;margin:0;">
            Send to every active user instead
        </label>
        <label>Message
            <textarea name="message" maxlength="500" required placeholder="What should they know?"></textarea>
        </label>
        <div><button class="button" type="submit">Send notification</button></div>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
