<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$groupId = (int)($_GET['group'] ?? 0);
$group = $groupId > 0 ? group_conversation($pdo, $groupId, $userId) : null;
if (!$group) {
    flash('That group is not available.', 'error');
    redirect('messages.php');
}

$members = room_members($pdo, $groupId);
$isChatAdmin = group_chat_is_admin($pdo, $groupId, $userId);
$q = trim((string)($_GET['q'] ?? ''));
$candidates = count($members) < GROUP_CHAT_MAX_MEMBERS ? group_member_candidates($pdo, $groupId, $q) : [];
$optionsUrl = 'conversation_options.php?group=' . $groupId;

$pageTitle = 'Group settings · ' . $group['title'];
require __DIR__ . '/includes/header.php';
?>
<div class="narrow group-settings">
    <div class="group-settings-head">
        <?php back_link(url('messages.php?group=' . $groupId), $group['title']); ?>
        <h1>Group settings</h1>
        <p class="muted">Change the name, add people, or leave the conversation.</p>
    </div>

    <section class="card group-settings-section" id="name">
        <div class="group-settings-section-head">
            <h2><?= icon('edit') ?> Group name</h2>
        </div>
        <form method="post" action="<?= e(url('conversation_action.php')) ?>" class="group-settings-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="rename">
            <input type="hidden" name="group" value="<?= $groupId ?>">
            <label class="field">
                <span>Name</span>
                <input type="text" name="title" maxlength="120" required value="<?= e($group['title']) ?>">
            </label>
            <button class="button" type="submit">Save name</button>
        </form>
    </section>

    <section class="card group-settings-section" id="members">
        <div class="group-settings-section-head">
            <h2><?= icon('users') ?> Members <span class="muted"><?= count($members) ?>/<?= GROUP_CHAT_MAX_MEMBERS ?></span></h2>
            <?php if ($isChatAdmin): ?><span class="muted">You are a chat admin</span><?php endif; ?>
        </div>
        <div class="group-member-list">
            <?php foreach ($members as $member): ?>
                <?php $memberIsAdmin = ($member['chat_role'] ?? 'member') === 'admin'; ?>
                <div class="group-member-row">
                    <a class="group-member" href="<?= e(url('profile.php?id=' . (int)$member['id'])) ?>">
                        <?= avatar_html($member['profile_picture'], $member['name'], 'avatar avatar-small') ?>
                        <span class="group-member-body">
                            <strong><?= user_name($member['name'], $member['role'] ?? null) ?><?php if ((int)$member['id'] === $userId): ?> <span class="group-member-you">You</span><?php endif; ?><?php if ($memberIsAdmin): ?> <span class="group-member-role">Chat admin</span><?php endif; ?></strong>
                            <?php if (!empty($member['headline'])): ?><small><?= e($member['headline']) ?></small><?php endif; ?>
                        </span>
                    </a>
                    <?php if ($isChatAdmin && (int)$member['id'] !== $userId): ?>
                    <div class="card-menu group-member-menu" data-card-menu>
                        <button class="card-menu-trigger" type="button" data-card-menu-trigger aria-haspopup="true" aria-expanded="false" aria-label="Member options" title="Member options"><?= icon('more') ?></button>
                        <div class="card-menu-panel" hidden data-card-menu-panel>
                            <?php if (!$memberIsAdmin): ?>
                            <form method="post" action="<?= e(url('conversation_action.php')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="promote_member">
                                <input type="hidden" name="group" value="<?= $groupId ?>">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button class="card-menu-item" type="submit"><?= icon('check') ?> Make admin</button>
                            </form>
                            <?php endif; ?>
                            <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Remove <?= e($member['name']) ?> from this group?">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="kick_member">
                                <input type="hidden" name="group" value="<?= $groupId ?>">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button class="card-menu-item card-menu-danger" type="submit"><?= icon('trash') ?> Remove</button>
                            </form>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="card group-settings-section" id="add-people">
        <div class="group-settings-section-head">
            <h2><?= icon('user-plus') ?> Add people</h2>
            <?php if ($candidates): ?><span class="muted"><?= count($candidates) ?> available</span><?php endif; ?>
        </div>
        <?php if (count($members) >= GROUP_CHAT_MAX_MEMBERS): ?>
            <p class="muted">This group is full (<?= GROUP_CHAT_MAX_MEMBERS ?> members).</p>
        <?php else: ?>
            <form class="group-create-search" method="get" action="<?= e(url('conversation_options.php')) ?>" role="search">
                <input type="hidden" name="group" value="<?= $groupId ?>">
                <input class="search-field" type="search" name="q" value="<?= e($q) ?>" placeholder="Search developers…" aria-label="Search developers to add">
            </form>
            <?php if (!$candidates): ?>
                <p class="muted"><?= $q !== '' ? 'No developers match that search.' : 'Everyone available is already in this group.' ?></p>
            <?php else: ?>
                <form method="post" action="<?= e(url('conversation_action.php')) ?>" class="group-settings-add">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add_members">
                    <input type="hidden" name="group" value="<?= $groupId ?>">
                    <div class="group-create-list">
                        <?php foreach ($candidates as $candidate): ?>
                            <label class="group-create-person">
                                <input type="checkbox" name="member_ids[]" value="<?= (int)$candidate['id'] ?>">
                                <?= avatar_html($candidate['profile_picture'], $candidate['name'], 'avatar avatar-small') ?>
                                <span class="group-create-person-body">
                                    <strong><?= user_name($candidate['name'], $candidate['role'] ?? null) ?></strong>
                                    <?php if (!empty($candidate['headline'])): ?><small><?= e($candidate['headline']) ?></small><?php endif; ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="group-create-actions">
                        <button class="button" type="submit"><?= icon('user-plus') ?> Add selected</button>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="card group-settings-section group-settings-danger">
        <div class="group-settings-section-head">
            <h2><?= icon('logout') ?> Leave group</h2>
        </div>
        <p class="muted">Leave this conversation. The group and its messages stay for everyone else.</p>
        <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Leave <?= e($group['title']) ?>? You will stop receiving its messages.">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="group" value="<?= $groupId ?>">
            <button class="button button-danger" type="submit"><?= icon('trash') ?> Leave group</button>
        </form>
    </section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>