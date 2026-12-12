<?php
/**
 * Group call panel, shared by a project room (room.php) and a group chat
 * (messages.php). assets/room-call.js fills the tile grid and drives the
 * buttons. Without JavaScript the panel stays hidden and the chat still works.
 *
 * A project room shows the panel inside its own page, as it always has. A
 * group chat opens it in the call modal instead, so the call does not push the
 * conversation down and looks like a one-to-one call. Set $roomCallAsModal
 * before this include to get the modal.
 */
$roomCallModal = !empty($roomCallAsModal);
?>
<?php if ($roomCallModal): ?>
<div class="call-overlay room-call-overlay" data-room-call-overlay hidden>
    <div class="call-card call-card-group" role="dialog" aria-modal="true" aria-label="Group call">
<?php endif; ?>
<section class="card room-call" data-room-call hidden aria-label="Group video call">
    <div class="room-call-head">
        <h2 data-room-call-title>Group video call</h2>
        <span class="room-call-status" data-room-call-status role="status" aria-live="polite">Starting…</span>
        <button class="button button-small" type="button" data-room-call-join hidden title="Join the group video call">Join call</button>
        <button class="room-call-close" type="button" data-room-call-close hidden title="Close the call panel">Close</button>
    </div>
    <div class="room-call-body">
        <div class="room-call-grid" data-room-call-grid data-count="1"></div>
        <aside class="room-call-people" aria-label="People in the call">
            <h3>In the call <span data-room-call-count>1</span></h3>
            <ul class="room-call-people-list" data-room-call-people-list></ul>
        </aside>
    </div>
    <p class="room-call-toasts" data-room-call-toasts role="status" aria-live="polite"></p>
    <div class="call-people room-call-add-people" data-room-call-add-people hidden>
        <p class="call-people-title">Add people to this call</p>
        <input class="call-people-search" type="search" data-room-call-people-search placeholder="Search people" aria-label="Search people by name">
        <div class="call-people-list" data-room-call-add-list></div>
        <p class="call-people-status" data-room-call-add-status hidden></p>
    </div>
    <div class="room-call-bar">
        <button class="button button-small button-secondary" type="button" data-room-call-add hidden aria-expanded="false" title="Add people to this call" aria-label="Add people to this call"><?= icon('users') ?></button>
        <button class="button button-small button-secondary" type="button" data-room-call-mute aria-pressed="false" title="Mute microphone" aria-label="Mute microphone"><span data-icon-mic><?= icon('mic') ?></span><span data-icon-mic-off hidden><?= icon('mic-off') ?></span></button>
        <button class="button button-small button-secondary" type="button" data-room-call-camera aria-pressed="false" title="Turn camera off" aria-label="Turn camera off"><span data-icon-video><?= icon('video') ?></span><span data-icon-video-off hidden><?= icon('video-off') ?></span></button>
        <button class="button button-small room-call-leave" type="button" data-room-call-leave title="Leave the call"><?= icon('logout', 'room-call-leave-icon-room') ?><?= icon('phone', 'room-call-leave-icon-card') ?> <span>Leave call</span></button>
    </div>
</section>
<?php if ($roomCallModal): ?>
    </div>
</div>
<?php endif; ?>
