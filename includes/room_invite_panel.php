<?php
/**
 * Owner-only invite panel for a project room.
 *
 * Expects: $projectId, $room (nullable), $inviteQ, $inviteCandidates,
 *          $pendingInvites, $invitePage (room.php|project.php), $inviteReturn.
 */
$inviteQ = $inviteQ ?? '';
$inviteCandidates = $inviteCandidates ?? [];
$pendingInvites = $pendingInvites ?? [];
$members = $members ?? [];
$ownerId = $ownerId ?? 0;
$invitePage = $invitePage ?? 'room.php';
$inviteReturn = $inviteReturn ?? 'room.php?id=' . $projectId;
?>
<details class="room-invite" id="room-invite"<?= $inviteQ !== '' ? ' open' : '' ?>>
    <summary>Invite people</summary>
    <?php if (!$room): ?><p class="muted">Inviting someone starts the room.</p><?php endif; ?>
    <?php /* The fragment keeps the panel in view after the search reloads the page. */ ?>
    <form class="room-invite-search" method="get" action="<?= e(url($invitePage) . '#room-invite') ?>">
        <input type="hidden" name="id" value="<?= $projectId ?>">
        <input class="search-field" type="search" name="invite_q" value="<?= e($inviteQ) ?>" placeholder="Search people by name or email" aria-label="Search people to invite">
        <button class="button button-small button-secondary" type="submit">Search</button>
    </form>
    <?php if ($inviteQ !== ''): ?>
        <?php if (!$inviteCandidates): ?>
            <p class="muted">No one new matches “<?= e($inviteQ) ?>”.</p>
        <?php else: ?>
            <ul class="room-invite-list">
                <?php foreach ($inviteCandidates as $candidate): ?>
                    <li class="room-invite-row">
                        <span class="room-invite-person"><?= avatar_html($candidate['profile_picture'], $candidate['name'], 'avatar avatar-tiny') ?> <?= user_name($candidate['name'], $candidate['role'] ?? null) ?><?php if (!empty($candidate['headline'])): ?> <span class="muted">· <?= e($candidate['headline']) ?></span><?php endif; ?></span>
                        <form action="<?= e(url('room_invite.php')) ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="project_id" value="<?= $projectId ?>">
                            <input type="hidden" name="user_id" value="<?= (int)$candidate['id'] ?>">
                            <input type="hidden" name="return_to" value="<?= e($inviteReturn) ?>">
                            <input type="hidden" name="action" value="invite">
                            <button class="button button-small" type="submit">Invite</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($members): ?>
        <h3 class="room-invite-heading">Members</h3>
        <ul class="room-invite-list">
            <?php foreach ($members as $member): ?>
                <li class="room-invite-row">
                    <span class="room-invite-person"><?= avatar_html($member['profile_picture'], $member['name'], 'avatar avatar-tiny') ?> <?= user_name($member['name'], $member['role'] ?? null) ?><?php if ((int)$member['id'] === $ownerId): ?> <span class="muted">· owner</span><?php endif; ?></span>
                    <?php if ((int)$member['id'] !== $ownerId): ?>
                        <form action="<?= e(url('room_invite.php')) ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="project_id" value="<?= $projectId ?>">
                            <input type="hidden" name="user_id" value="<?= (int)$member['id'] ?>">
                            <input type="hidden" name="return_to" value="<?= e($inviteReturn) ?>">
                            <input type="hidden" name="action" value="remove_member">
                            <button class="button button-small button-secondary" type="submit">Remove</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($pendingInvites): ?>
        <h3 class="room-invite-heading">Pending invites</h3>
        <ul class="room-invite-list">
            <?php foreach ($pendingInvites as $pending): ?>
                <li class="room-invite-row">
                    <span class="room-invite-person"><?= user_name($pending['name'], $pending['role'] ?? null) ?></span>
                    <form action="<?= e(url('room_invite.php')) ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="project_id" value="<?= $projectId ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$pending['user_id'] ?>">
                        <input type="hidden" name="return_to" value="<?= e($inviteReturn) ?>">
                        <input type="hidden" name="action" value="revoke">
                        <button class="button button-small button-secondary" type="submit">Cancel invite</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</details>
