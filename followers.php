<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$viewer = current_user();
$id = (int)($_GET['id'] ?? ($viewer['id'] ?? 0));
if ($id <= 0) redirect('developers.php');

$stmt = $pdo->prepare('SELECT id, name, role FROM users WHERE id = ?');
$stmt->execute([$id]);
$profile = $stmt->fetch();
if (!$profile) { http_response_code(404); exit('User not found.'); }

$view = ($_GET['view'] ?? '') === 'following' ? 'following' : 'followers';

$countStmt = $pdo->prepare('SELECT (SELECT COUNT(*) FROM follows WHERE followed_id = ?) followers_count, (SELECT COUNT(*) FROM follows WHERE follower_id = ?) following_count');
$countStmt->execute([$id, $id]);
$counts = $countStmt->fetch();

$limit = 20;
// The row set matches the counts shown on the profile, so both agree.
if ($view === 'followers') {
    $where = 'f.followed_id = ?';
    $join = 'JOIN users u ON u.id = f.follower_id';
} else {
    $where = 'f.follower_id = ?';
    $join = 'JOIN users u ON u.id = f.followed_id';
}
$totalStmt = $pdo->prepare("SELECT COUNT(*) FROM follows f {$join} WHERE {$where}");
$totalStmt->execute([$id]);
$totalPages = max(1, (int)ceil((int)$totalStmt->fetchColumn() / $limit));
$page = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);
$offset = ($page - 1) * $limit;

$peopleStmt = $pdo->prepare("SELECT u.id, u.name, u.headline, u.role, u.profile_picture
    FROM follows f {$join}
    WHERE {$where}
    ORDER BY f.created_at DESC, u.name
    LIMIT {$limit} OFFSET {$offset}");
$peopleStmt->execute([$id]);
$people = $peopleStmt->fetchAll();

// Which of the listed people the viewer already follows.
$followingIds = [];
if ($viewer && $people) {
    $ids = array_map('intval', array_column($people, 'id'));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $followStmt = $pdo->prepare("SELECT followed_id FROM follows WHERE follower_id = ? AND followed_id IN ($marks)");
    $followStmt->execute(array_merge([(int)$viewer['id']], $ids));
    $followingIds = array_map('intval', array_column($followStmt->fetchAll(), 'followed_id'));
}

$returnTo = 'followers.php?id=' . $id . ($view === 'following' ? '&view=following' : '');
$pageTitle = $profile['name'] . ' · ' . ucfirst($view);
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <div class="feed-heading">
        <h2><a href="<?= e(url('profile.php?id=' . $id)) ?>" class="title-link"><?= e($profile['name']) ?></a></h2>
        <span><?= (int)$counts['followers_count'] ?> followers · <?= (int)$counts['following_count'] ?> following</span>
    </div>
    <nav class="type-tabs" aria-label="Followers and following">
        <a class="type-tab <?= $view === 'followers' ? 'active' : '' ?>" href="<?= e(url('followers.php?id=' . $id)) ?>"<?= $view === 'followers' ? ' aria-current="page"' : '' ?>>Followers (<?= (int)$counts['followers_count'] ?>)</a>
        <a class="type-tab <?= $view === 'following' ? 'active' : '' ?>" href="<?= e(url('followers.php?id=' . $id . '&view=following')) ?>"<?= $view === 'following' ? ' aria-current="page"' : '' ?>>Following (<?= (int)$counts['following_count'] ?>)</a>
    </nav>

    <?php if (!$people): ?>
        <div class="card empty-state"><?= $view === 'followers' ? 'No followers yet.' : 'Not following anyone yet.' ?></div>
    <?php endif; ?>

    <?php foreach ($people as $person): ?>
    <div class="card" style="padding:14px;display:flex;gap:12px;align-items:flex-start;">
        <a class="card-link" href="<?= e(url('profile.php?id=' . (int)$person['id'])) ?>" style="display:flex;gap:12px;flex:1;min-width:0;">
            <?= avatar_html($person['profile_picture'], $person['name'], 'avatar') ?>
            <div style="flex:1;min-width:0;">
                <div class="name-row">
                    <strong class="developer-name"><?= user_name($person['name'], $person['role'] ?? null) ?></strong>
                </div>
                <?php if (!empty($person['headline'])): ?><div class="profile-headline"><?= e($person['headline']) ?></div><?php endif; ?>
            </div>
        </a>
        <?php if ($viewer && (int)$viewer['id'] !== (int)$person['id']): ?>
        <form action="<?= e(url('follow.php')) ?>" method="post" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="user_id" value="<?= (int)$person['id'] ?>">
            <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
            <button class="button button-small button-secondary" type="submit" style="padding:4px 10px;font-size:12px;"><?= in_array((int)$person['id'], $followingIds, true) ? 'Following' : 'Follow' ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php render_pagination('followers.php', $page, $totalPages, ['id' => $id, 'view' => $view === 'following' ? 'following' : null]); ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
