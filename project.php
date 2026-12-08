<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
  SELECT p.*, u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
         c.category_name,
         (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
         (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count
  FROM posts p
  JOIN users u ON u.id = p.user_id
  LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.id = ? AND p.post_type = 'project'
");
$stmt->execute([$id]);
$project = $stmt->fetch();

if (!$project || !can_view_post($pdo, $project, $user)) { http_response_code(404); exit('Project not found.'); }

$project = hydrate_post_view($pdo, $project, $user);

// Project team room: one conversation per project, created on first join.
$room = project_room($pdo, $id);
$roomMembers = $room ? (int)$room['member_count'] : 0;
$roomJoined = $user && $room ? is_project_room_member($pdo, (int)$room['id'], (int)$user['id']) : false;
$roomInvite = $user && $room && !$roomJoined ? room_invite_for($pdo, (int)$room['id'], (int)$user['id']) : null;
$isOwner = $user && (int)$user['id'] === (int)$project['user_id'];
$inviteQ = $isOwner ? trim((string)($_GET['invite_q'] ?? '')) : '';
$inviteCandidates = $inviteQ !== '' ? room_invite_candidates($pdo, $room ? (int)$room['id'] : 0, $inviteQ, 8, $user ? (int)$user['id'] : 0) : [];
$pendingInvites = $room ? room_invites($pdo, (int)$room['id']) : [];
$members = $room ? room_members($pdo, (int)$room['id']) : [];
$roomLastMessage = null;
if ($room) {
    $lastStmt = $pdo->prepare('SELECT m.id, m.body, m.created_at, m.sender_id, u.name AS sender_name
        FROM messages m JOIN users u ON u.id = m.sender_id
        WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT 1');
    $lastStmt->execute([(int)$room['id']]);
    $roomLastMessage = $lastStmt->fetch() ?: null;
}
['title' => $pageTitle, 'description' => $pageDescription, 'canonical' => $canonicalUrl, 'og_type' => $ogType, 'og_image' => $ogImage, 'robots' => $robots]
    = post_page_meta($project, 'project.php', 'Project Showcase', 'A project showcase on Koodbook.');
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php post_breadcrumb($project, 'projects.php', 'Projects'); ?>
<article class="card post">
    <div class="post-head">
        <a class="author" href="<?= e(url('profile.php?id=' . $project['user_id'])) ?>">
            <?= avatar_html($project['author_picture'], $project['author_name']) ?>
            <span>
                <strong><?= user_name($project['author_name'], $project['author_role'] ?? null) ?></strong>
                <?php if (!empty($project['author_headline'])): ?><small class="author-headline"><?= e($project['author_headline']) ?></small><?php endif; ?>
                <small><?= e(time_ago($project['created_at'])) ?></small>
            </span>
        </a>
        <div class="post-head-right">
            <?php if (!empty($project['is_pinned'])) pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?>
            <span class="type-pill type-project">Project</span>
            <?php visibility_pill($project); ?>
            <?php if ($user): ?>
                <?php post_options_menu($project, $user, 'project.php?id=' . $id, 'Delete this project permanently?'); ?>
            <?php endif; ?>
        </div>
    </div>

    <h2><?= e($project['title']) ?></h2>

    <div class="post-content"><?= render_markdown($project['content']) ?></div>

    <?php if (!empty($project['repository_url']) || !empty($project['demo_url'])): ?>
        <div class="project-links">
            <?php if (!empty($project['repository_url'])): ?><a class="chip-link" href="<?= e($project['repository_url']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('code') ?> Repository ↗</a><?php endif; ?>
            <?php if (!empty($project['demo_url'])): ?><a class="chip-link" href="<?= e($project['demo_url']) ?>" target="_blank" rel="noopener noreferrer"><?= icon('home') ?> Live Demo ↗</a><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php render_post_gallery($project, 'Project screenshot'); ?>

    <?php if (!empty($project['tags'])): ?>
        <div class="tag-row">
            <?php foreach ($project['tags'] as $tag): ?>
                <a class="tag-chip" href="<?= e(url('projects.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="post-stats"><span><?= (int)$project['like_count'] ?> likes</span><span><?= (int)$project['comment_count'] ?> comments</span></div>

    <div class="post-actions">
        <?php if ($user): ?>
        <form action="<?= e(url('toggle_like.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('project.php?id=' . $id) ?>">
            <button class="action-button <?= $project['liked_by_me'] ? 'is-liked' : '' ?>" type="submit"><?= icon('heart') ?> <?= $project['liked_by_me'] ? 'Liked' : 'Like' ?></button>
        </form>
        <form action="<?= e(url('toggle_bookmark.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('project.php?id=' . $id) ?>">
            <button class="action-button <?= $project['bookmarked_by_me'] ? 'is-bookmarked' : '' ?>" type="submit"><?= icon('bookmark') ?> <?= $project['bookmarked_by_me'] ? 'Saved' : 'Save' ?></button>
        </form>
        <?php else: ?>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('heart') ?> Like</a>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('bookmark') ?> Save</a>
        <?php endif; ?>
        <a class="action-button" href="#comment-form"><?= icon('comment') ?> Comment</a>
        <a class="action-button action-room" href="<?= e(url('room.php?id=' . $id)) ?>"><?= icon('users') ?> <?= $roomJoined ? 'Team room' : ($roomInvite ? 'Invited' : 'Project room') ?><?= $roomMembers ? ' · ' . $roomMembers : '' ?></a>
        <?php if ($user && (int)$user['id'] !== (int)$project['user_id']): ?>
        <a class="action-button" href="<?= e(url('messages.php?with=' . (int)$project['user_id'])) ?>"><?= icon('send') ?> Message author</a>
        <?php endif; ?>
        <button type="button" class="action-button" data-share="<?= e(url('project.php?id=' . $id)) ?>"><?= icon('share') ?> Share</button>
    </div>

    <?php if ($room): ?>
    <section class="room-activity" aria-label="Project room activity">
        <div class="room-activity-head">
            <h3><?= icon('users') ?> Project room</h3>
            <span class="room-count"><?= $roomMembers ?> member<?= $roomMembers === 1 ? '' : 's' ?></span>
        </div>
        <?php if ($roomLastMessage): ?>
            <p class="room-activity-preview">“<?= e(mb_strimwidth($roomLastMessage['body'], 0, 140, '…')) ?>”</p>
            <div class="room-activity-meta">
                <span class="room-activity-byline"><?= e($roomLastMessage['sender_name']) ?> · <?= e(time_ago($roomLastMessage['created_at'])) ?></span>
                <?php if ($user && (int)$user['id'] !== (int)$roomLastMessage['sender_id']): ?>
                <div class="card-menu room-activity-menu" data-card-menu>
                    <button class="card-menu-trigger room-activity-menu-trigger" type="button" data-card-menu-trigger aria-haspopup="true" aria-expanded="false" aria-label="Message options" title="Message options"><?= icon('more') ?></button>
                    <div class="card-menu-panel" hidden data-card-menu-panel>
                        <a class="card-menu-item card-menu-danger" href="<?= e(report_url('message', (int)$roomLastMessage['id'], 'project.php?id=' . $id)) ?>"><?= icon('flag') ?> Report</a>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <p class="room-activity-preview muted">No messages yet — the thread is ready when the team is.</p>
        <?php endif; ?>
        <a class="button button-small button-secondary" href="<?= e(url('room.php?id=' . $id)) ?>"><?= $roomJoined ? 'Open room' : 'View room' ?></a>
        <?php if ($roomInvite): ?>
            <p class="room-activity-note">You're invited — open the room to accept.</p>
        <?php elseif (!$roomJoined): ?>
            <p class="room-activity-note">Invite-only — ask <?= user_name($project['author_name'], $project['author_role'] ?? null) ?> for an invite.</p>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($isOwner): ?>
        <?php $projectId = $id; $ownerId = (int)$project['user_id']; $invitePage = 'project.php'; $inviteReturn = 'project.php?id=' . $id; require __DIR__ . '/includes/room_invite_panel.php'; ?>
    <?php endif; ?>

    <!-- Comments -->
    <?php
    $page = max(1, (int)($_GET['page'] ?? 1));
    $commentSort = normalise_comment_sort($_GET['comments'] ?? 'newest');
    $expandedRootId = max(0, (int)($_GET['all_replies'] ?? 0));
    if (isset($_GET['comment_id'])) {
        $located = comment_locate($pdo, $id, (int)$_GET['comment_id'], 30, $commentSort);
        if ($located) {
            $page = $located['page'];
            $expandedRootId = $located['root_id'];
        }
    }
    $comments = comment_thread_page($pdo, $id, $page, 30, $expandedRootId ?: null, $user ? (int)$user['id'] : 0, $commentSort);
    ?>
    <div class="comments-toolbar" id="comments">
        <h3 class="comments-heading">Comments</h3>
        <?php comment_sort_tabs('project.php', $id, $commentSort); ?>
    </div>
    <div class="comment-list">
        <?php if ($user): ?>
        <form class="comment-form comment-form-top" id="comment-form" action="<?= e(url('add_comment.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="context" value="project">
            <input type="hidden" name="return_page" value="<?= $page ?>">
            <input type="hidden" name="comment_sort" value="<?= e($commentSort) ?>">
            <input name="comment" maxlength="2000" placeholder="Write a comment..." required data-emoji-input data-mention-input>
            <?= emoji_picker() ?>
            <?= gif_picker() ?>
            <button class="button button-small" type="submit">Comment</button>
        </form>
        <?php endif; ?>
        <?php render_comment_section($comments, $project, $user, 'project'); ?>
    </div>
</article>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>