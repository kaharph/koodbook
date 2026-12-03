<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$groupId = (int)($_GET['group'] ?? 0);
$withId = (int)($_GET['with'] ?? 0);
$conversationId = 0;
$title = '';
$backUrl = 'messages.php';
$backLabel = 'Messages';

if ($groupId > 0) {
    $group = group_conversation($pdo, $groupId, $userId);
    if (!$group) {
        flash('That group is not available.', 'error');
        redirect('messages.php');
    }
    $conversationId = $groupId;
    $title = (string)$group['title'];
    $backUrl = 'messages.php?group=' . $groupId;
    $backLabel = $title;
} elseif ($withId > 0) {
    $peerStmt = $pdo->prepare("SELECT id, name, role, profile_picture FROM users WHERE id = ? AND status = 'active'");
    $peerStmt->execute([$withId]);
    $peer = $peerStmt->fetch();
    if (!$peer || $withId === $userId) {
        flash('That conversation is not available.', 'error');
        redirect('messages.php');
    }
    $conversationId = (int)(find_direct_conversation($pdo, $userId, $withId) ?? 0);
    $title = (string)$peer['name'];
    $backUrl = 'messages.php?with=' . $withId;
    $backLabel = $title;
} else {
    redirect('messages.php');
}

$attachments = conversation_attachment_items($pdo, $conversationId);
$links = conversation_link_items($pdo, $conversationId);
$photos = array_values(array_filter($attachments, static fn(array $item): bool => $item['kind'] === 'image'));
$files = array_values(array_filter($attachments, static fn(array $item): bool => $item['kind'] !== 'image'));
$counts = ['photos' => count($photos), 'files' => count($files), 'links' => count($links)];
$tab = (string)($_GET['tab'] ?? 'photos');
if (!isset($counts[$tab])) $tab = 'photos';
$baseQuery = $groupId > 0 ? ['group' => $groupId] : ['with' => $withId];
$tabUrl = static function (string $name) use ($baseQuery): string {
    return url('conversation_media.php?' . http_build_query($baseQuery + ['tab' => $name]));
};

$pageTitle = 'Media · ' . $title;
require __DIR__ . '/includes/header.php';
?>
<div class="narrow conversation-media">
    <div class="group-settings-head">
        <?php back_link(url($backUrl), $backLabel); ?>
        <h1>Photos, files &amp; links</h1>
        <p class="muted">Everything shared in this conversation.</p>
    </div>

    <nav class="media-tabs" aria-label="Conversation media">
        <?php foreach (['photos' => 'Photos', 'files' => 'Files', 'links' => 'Links'] as $key => $label): ?>
            <a class="media-tab<?= $tab === $key ? ' active' : '' ?>" href="<?= e($tabUrl($key)) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?> <span><?= (int)$counts[$key] ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <section class="card media-panel">
        <?php if ($tab === 'photos'): ?>
            <?php if (!$photos): ?>
                <p class="media-empty">No photos have been shared yet.</p>
            <?php else: ?>
                <div class="media-grid">
                    <?php foreach ($photos as $photo): ?>
                        <?php $photoThumb = $photo['url'] . (str_contains($photo['url'], '?') ? '&' : '?') . 'size=480'; ?>
                        <a class="media-photo" href="<?= e($photo['url']) ?>" target="_blank" rel="noopener" title="<?= e($photo['name']) ?>">
                            <img src="<?= e($photoThumb) ?>" alt="<?= e($photo['name']) ?>" loading="lazy" decoding="async">
                            <span><?= e($photo['sender_name']) ?> · <?= e(time_ago($photo['created_at'])) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php elseif ($tab === 'files'): ?>
            <?php if (!$files): ?>
                <p class="media-empty">No files have been shared yet.</p>
            <?php else: ?>
                <div class="media-file-list">
                    <?php foreach ($files as $file): ?>
                        <?php $fileIcon = $file['kind'] === 'video' ? 'video' : ($file['kind'] === 'audio' ? 'mic' : 'paperclip'); ?>
                        <a class="media-file" href="<?= e($file['url'] . '&download=1') ?>">
                            <span class="media-file-icon"><?= icon($fileIcon) ?></span>
                            <span class="media-file-body">
                                <strong><?= e($file['name']) ?></strong>
                                <small><?= e($file['sender_name']) ?> · <?= e(time_ago($file['created_at'])) ?><?= $file['size'] > 0 ? ' · ' . e(format_bytes((int)$file['size'])) : '' ?></small>
                            </span>
                            <span class="media-file-download"><?= icon('download') ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php else: ?>
            <?php if (!$links): ?>
                <p class="media-empty">No links have been shared yet.</p>
            <?php else: ?>
                <div class="media-link-list">
                    <?php foreach ($links as $link): ?>
                        <a class="media-link" href="<?= e($link['url']) ?>" target="_blank" rel="noopener noreferrer nofollow">
                            <span class="media-link-icon"><?= icon('link') ?></span>
                            <span class="media-link-body">
                                <strong><?= e($link['host'] !== '' ? $link['host'] : $link['url']) ?></strong>
                                <small><?= e($link['url']) ?></small>
                                <span><?= e($link['sender_name']) ?> · <?= e(time_ago($link['created_at'])) ?></span>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>*** End Patch