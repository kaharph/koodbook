</main>
<footer class="footer">
    <div class="footer-inner">
        <div class="footer-brand"><span class="brand-mark brand-mark-small">K</span> Koodbook</div>
        <p class="footer-tagline">Build. Share. Debug. Repeat.</p>
        <nav class="footer-links" aria-label="Footer">
            <a href="<?= e(url('index.php')) ?>">Feed</a>
            <a href="<?= e(url('questions.php')) ?>">Questions</a>
            <a href="<?= e(url('snippets.php')) ?>">Snippets</a>
            <a href="<?= e(url('projects.php')) ?>">Projects</a>
            <a href="<?= e(url('developers.php')) ?>">Developers</a>
        </nav>
        <p class="footer-note">A community for developers, by developers.</p>
    </div>
</footer>
<button class="to-top" type="button" data-to-top hidden aria-label="Back to top" title="Back to top"><?= icon('arrow-up') ?></button>
<?php
$footerPage = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$footerUser = $user ?? current_user();
$showComposerModal = $footerUser && $footerPage !== 'index.php'
    && !str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/admin/');
if ($showComposerModal) {
    require __DIR__ . '/composer_modal.php';
}
// Calls ring on every signed-in page, not only on the chat page.
$showCallDialog = $footerUser && PHP_SAPI !== 'cli'
    && !str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/admin/');
$callTonesFile = __DIR__ . '/../assets/call-tones.js';
$callTonesVersion = is_file($callTonesFile) ? (string) filemtime($callTonesFile) : '1';
$callScriptFile = __DIR__ . '/../assets/call-global.js';
$callScriptVersion = is_file($callScriptFile) ? (string) filemtime($callScriptFile) : '1';
$composerModalFile = __DIR__ . '/../assets/composer-modal.js';
$composerModalVersion = is_file($composerModalFile) ? (string) filemtime($composerModalFile) : '1';
$hljsFile = __DIR__ . '/../assets/vendor/highlight.min.js';
$hljsVersion = is_file($hljsFile) ? (string) filemtime($hljsFile) : '1';
$scriptFile = __DIR__ . '/../assets/app.js';
$scriptVersion = is_file($scriptFile) ? (string) filemtime($scriptFile) : '1';
$emojiFile = __DIR__ . '/../assets/emoji.js';
$emojiVersion = is_file($emojiFile) ? (string) filemtime($emojiFile) : '1';
$mentionFile = __DIR__ . '/../assets/mentions.js';
$mentionVersion = is_file($mentionFile) ? (string) filemtime($mentionFile) : '1';
$editorFile = __DIR__ . '/../assets/image-editor.js';
$editorVersion = is_file($editorFile) ? (string) filemtime($editorFile) : '1';
?>
<?php require __DIR__ . '/mobile_nav.php'; ?>
<script src="<?= e(url('assets/vendor/highlight.min.js')) ?>?v=<?= e($hljsVersion) ?>"></script>
<script src="<?= e(url('assets/confirm.js')) ?>?v=<?= e(is_file(__DIR__ . '/../assets/confirm.js') ? (string) filemtime(__DIR__ . '/../assets/confirm.js') : '1') ?>"></script>
<script src="<?= e(url('assets/image-editor.js')) ?>?v=<?= e($editorVersion) ?>"></script>
<script src="<?= e(url('assets/emoji.js')) ?>?v=<?= e($emojiVersion) ?>"></script>
<script src="<?= e(url('assets/gifs.js')) ?>?v=<?= e(is_file(__DIR__ . '/../assets/gifs.js') ? (string) filemtime(__DIR__ . '/../assets/gifs.js') : '1') ?>"></script>
<script src="<?= e(url('assets/mentions.js')) ?>?v=<?= e($mentionVersion) ?>"></script>
<script src="<?= e(url('assets/app.js')) ?>?v=<?= e($scriptVersion) ?>"></script>
<?php if ($showComposerModal): ?>
<script src="<?= e(url('assets/composer-modal.js')) ?>?v=<?= e($composerModalVersion) ?>"></script>
<?php endif; ?>
<?php if ($showCallDialog): ?>
<?php require __DIR__ . '/call_dialog.php'; ?>
<script type="application/json" id="global-call-config"><?= json_encode([
    'userId' => (int)$footerUser['id'],
    'userName' => (string)$footerUser['name'],
    'tokenUrl' => url('ws_token.php'),
    'iceServers' => call_ice_servers(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/call-tones.js')) ?>?v=<?= e($callTonesVersion) ?>"></script>
<script src="<?= e(url('assets/call-global.js')) ?>?v=<?= e($callScriptVersion) ?>"></script>
<?php endif; ?>
</body>
</html>
