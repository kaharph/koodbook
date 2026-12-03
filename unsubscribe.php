<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

/**
 * One-click opt-out from an activity email. The link is signed with a key that
 * never leaves the server, so it works without a session yet cannot be forged
 * or pointed at another account. The confirmation form keeps mail scanners that
 * pre-fetch links from unsubscribing people by accident.
 */
$userId = (int)($_REQUEST['u'] ?? 0);
$kind = trim((string)($_REQUEST['k'] ?? ''));
$signature = trim((string)($_REQUEST['s'] ?? ''));
$signed = unsubscribe_signature_valid($pdo, $userId, $kind, $signature);
$column = $signed ? notification_email_column($kind) : null;
$label = $signed ? notification_email_kind_label($kind) : '';
$done = false;

if (!$signed) {
    http_response_code(404);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $column !== null) {
    // Only this activity bucket changes; the master switch and the others stay.
    $pdo->prepare("UPDATE users SET {$column} = 0 WHERE id = ?")->execute([$userId]);
    $done = true;
}

$pageTitle = 'Unsubscribe';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="card auth-card">
        <?php if (!$signed): ?>
            <h1>This link is not valid</h1>
            <p>The unsubscribe link is incomplete or was not issued for this account. You can change every email setting yourself.</p>
            <a class="button full" href="<?= e(url('settings.php?tab=notifications')) ?>">Open email settings</a>
        <?php elseif ($done): ?>
            <h1>You are unsubscribed</h1>
            <p>We will stop emailing you about <?= e($label) ?>. Your other email notifications are unchanged, and everything still appears on the <a href="<?= e(url('notifications.php')) ?>">Notifications page</a>.</p>
            <a class="button full" href="<?= e(url(current_user() ? 'settings.php?tab=notifications' : 'login.php')) ?>"><?= current_user() ? 'Email settings' : 'Log in' ?></a>
        <?php else: ?>
            <h1>Turn off these emails?</h1>
            <p>Stop emailing this account about <strong><?= e($label) ?></strong>. In-app notifications and your other emails are not affected.</p>
            <form method="post" action="<?= e(url('unsubscribe.php')) ?>">
                <input type="hidden" name="u" value="<?= (int)$userId ?>">
                <input type="hidden" name="k" value="<?= e($kind) ?>">
                <input type="hidden" name="s" value="<?= e($signature) ?>">
                <button class="button full" type="submit">Turn off <?= e($label) ?></button>
            </form>
            <p class="auth-foot">You can turn them back on at any time in Settings → Notifications.</p>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
