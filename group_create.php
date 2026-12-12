<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$error = '';
$title = '';
$selected = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $title = trim((string)($_POST['title'] ?? ''));
    $selected = array_values(array_unique(array_map('intval', (array)($_POST['member_ids'] ?? []))));
    try {
        if (has_styled_text($title)) throw new InvalidArgumentException(STYLED_TEXT_MESSAGE);
        $conversationId = create_group_conversation($pdo, $userId, $title, $selected);
        flash('Group created.');
        redirect('messages.php?group=' . $conversationId);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

// Opening this from a one-to-one chat preselects that person.
$withId = (int)($_GET['with'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $withId > 0 && $withId !== $userId) {
    $withStmt = $pdo->prepare("SELECT id, name FROM users WHERE id = ? AND status = 'active'");
    $withStmt->execute([$withId]);
    $withPeer = $withStmt->fetch();
    if ($withPeer) {
        $selected = [(int)$withPeer['id']];
        if ($title === '') $title = 'Group with ' . $withPeer['name'];
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$sql = "SELECT id, name, role, profile_picture, headline FROM users WHERE status = 'active' AND id <> ?";
$params = [$userId];
if ($q !== '') {
    $sql .= ' AND (name LIKE ? OR headline LIKE ?)';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql .= ' ORDER BY name ASC LIMIT 200';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$developers = $stmt->fetchAll();

$pageTitle = 'New group chat';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow group-create">
    <div class="group-create-head">
        <?php back_link(url('messages.php'), 'Messages'); ?>
        <h1>New group chat</h1>
        <p class="muted">Name the group and choose the developers you want in it.</p>
    </div>

    <?php if ($error !== ''): ?><div class="alert error" role="alert"><?= e($error) ?></div><?php endif; ?>

    <form class="group-create-search" method="get" action="<?= e(url('group_create.php')) ?>" role="search">
        <?php if (!empty($withPeer)): ?><input type="hidden" name="with" value="<?= (int)$withPeer['id'] ?>"><?php endif; ?>
        <input class="search-field" type="search" name="q" value="<?= e($q) ?>" placeholder="Search developers…" aria-label="Search developers">
    </form>

    <form class="card group-create-form" method="post" action="<?= e(url('group_create.php')) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label class="field">
            <span>Group name</span>
            <input type="text" name="title" maxlength="120" required value="<?= e($title) ?>" placeholder="e.g. Frontend study group" autofocus>
        </label>

        <div class="group-create-people-head">
            <span>Members</span>
            <span class="muted"><?= count($developers) ?> available</span>
        </div>
        <?php if (!empty($withPeer)): ?>
            <p class="muted group-create-with"><?= e($withPeer['name']) ?> is already selected because you started from your conversation.</p>
        <?php endif; ?>
        <?php if (!$developers): ?>
            <p class="muted">No developers match that search.</p>
        <?php else: ?>
            <div class="group-create-list">
                <?php foreach ($developers as $developer): ?>
                    <label class="group-create-person">
                        <input type="checkbox" name="member_ids[]" value="<?= (int)$developer['id'] ?>"<?= in_array((int)$developer['id'], $selected, true) ? ' checked' : '' ?>>
                        <?= avatar_html($developer['profile_picture'], $developer['name'], 'avatar avatar-small') ?>
                        <span class="group-create-person-body">
                            <strong><?= user_name($developer['name'], $developer['role'] ?? null) ?></strong>
                            <?php if (!empty($developer['headline'])): ?><small><?= e($developer['headline']) ?></small><?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="group-create-actions">
            <button class="button" type="submit"><?= icon('users') ?> Create group</button>
            <a class="button button-secondary" href="<?= e(url('messages.php')) ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>