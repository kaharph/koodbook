<?php
/**
 * Call dialog, printed on every signed-in page by includes/footer.php.
 * assets/call-global.js rings it wherever the person is, so a call is not
 * missed just because the chat page is closed.
 */
?>
<div class="call-overlay" data-call-overlay hidden>
    <div class="call-card" role="dialog" aria-modal="true" aria-label="Call">
        <div class="call-stage">
            <video class="call-remote" data-call-remote autoplay playsinline hidden></video>
            <video class="call-local" data-call-local autoplay playsinline muted hidden></video>
            <p class="call-placeholder" data-call-placeholder hidden></p>
        </div>
        <div class="call-bar">
            <span class="call-title" data-call-title>Call</span>
            <div class="call-actions">
                <button class="message-icon-button call-accept" type="button" data-call-accept hidden title="Accept call" aria-label="Accept call"><?= icon('phone') ?></button>
                <button class="message-icon-button call-decline" type="button" data-call-decline hidden title="Decline call" aria-label="Decline call"><?= icon('phone', 'phone-down') ?></button>
                <button class="message-icon-button" type="button" data-call-mute hidden aria-pressed="false" title="Mute microphone" aria-label="Mute microphone"><span data-icon-mic><?= icon('mic') ?></span><span data-icon-mic-off hidden><?= icon('mic-off') ?></span></button>
                <button class="message-icon-button" type="button" data-call-camera hidden aria-pressed="false" title="Turn camera off" aria-label="Turn camera off"><span data-icon-video><?= icon('video') ?></span><span data-icon-video-off hidden><?= icon('video-off') ?></span></button>
                <button class="message-icon-button" type="button" data-call-add hidden aria-expanded="false" title="Add people to this call" aria-label="Add people to this call"><?= icon('users') ?></button>
                <button class="message-icon-button call-hangup" type="button" data-call-hangup hidden title="Hang up" aria-label="Hang up"><?= icon('phone', 'phone-down') ?></button>
            </div>
            <p class="call-note" data-call-note hidden></p>
        </div>
        <div class="call-people" data-call-people hidden>
            <p class="call-people-title">Add people to this call</p>
            <div class="call-people-list" data-call-people-list></div>
            <p class="call-people-status" data-call-people-status hidden></p>
        </div>
    </div>
</div>
<div class="call-overlay" data-group-call-overlay hidden>
    <div class="call-card" role="dialog" aria-modal="true" aria-label="Group call">
        <div class="call-stage">
            <p class="call-placeholder" data-group-call-placeholder></p>
        </div>
        <div class="call-bar">
            <span class="call-title" data-group-call-title>Group call</span>
            <div class="call-actions">
                <a class="message-icon-button call-accept" data-group-call-join href="#" title="Join the call" aria-label="Join the call"><?= icon('phone') ?></a>
                <button class="message-icon-button call-decline" type="button" data-group-call-dismiss title="Dismiss this notice" aria-label="Dismiss this notice"><?= icon('phone', 'phone-down') ?></button>
            </div>
            <p class="call-note" data-group-call-note hidden></p>
        </div>
    </div>
</div>
