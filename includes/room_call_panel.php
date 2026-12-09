<?php
/**
 * Group video call panel, shared by a project room (room.php) and a group chat
 * (messages.php). assets/room-call.js fills the tile grid and drives the
 * buttons. Without JavaScript the panel stays hidden and the chat still works.
 */
?>
<section class="card room-call" data-room-call hidden aria-label="Group video call">
    <div class="room-call-head">
        <h2>Group video call</h2>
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
    <div class="room-call-bar">
        <button class="button button-small button-secondary" type="button" data-room-call-mute aria-pressed="false" title="Mute microphone" aria-label="Mute microphone"><span data-icon-mic><?= icon('mic') ?></span><span data-icon-mic-off hidden><?= icon('mic-off') ?></span></button>
        <button class="button button-small button-secondary" type="button" data-room-call-camera aria-pressed="false" title="Turn camera off" aria-label="Turn camera off"><span data-icon-video><?= icon('video') ?></span><span data-icon-video-off hidden><?= icon('video-off') ?></span></button>
        <button class="button button-small room-call-leave" type="button" data-room-call-leave title="Leave the call"><?= icon('hangup') ?> <span>Leave call</span></button>
    </div>
</section>
