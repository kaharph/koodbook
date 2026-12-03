<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// Chat uploads are private: only people in the conversation may read the file.
$user = require_login();
$userId = (int)$user['id'];

$messageId = (int)($_GET['id'] ?? 0);
$slot = (int)($_GET['slot'] ?? 0);
$stmt = $pdo->prepare('SELECT m.id, m.conversation_id, m.attachment_path, m.attachment_name, m.attachment_mime
    FROM messages m WHERE m.id = ? AND m.deleted_at IS NULL');
$stmt->execute([$messageId]);
$message = $stmt->fetch();

// slot 0 is the message's first file; a larger slot is an extra attachment row.
$attachment = null;
if ($message) {
    if ($slot > 0) {
        $extra = $pdo->prepare('SELECT path, name, mime, size FROM message_attachments WHERE id = ? AND message_id = ?');
        $extra->execute([$slot, $messageId]);
        $row = $extra->fetch();
        if ($row && (string)$row['path'] !== '') {
            $attachment = ['path' => (string)$row['path'], 'name' => (string)$row['name'], 'mime' => (string)$row['mime']];
        }
    } elseif ((string)$message['attachment_path'] !== '') {
        $attachment = [
            'path' => (string)$message['attachment_path'],
            'name' => (string)($message['attachment_name'] ?? 'attachment'),
            'mime' => (string)($message['attachment_mime'] ?? ''),
        ];
    }
}

$allowed = false;
if ($attachment !== null) {
    $member = $pdo->prepare('SELECT 1 FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $member->execute([(int)$message['conversation_id'], $userId]);
    $allowed = (bool)$member->fetchColumn();
}

if (!$allowed) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Attachment not found.');
}

$absolute = upload_absolute_path($attachment['path']);
if (!is_file($absolute)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Attachment not found.');
}

// Photos are served at a generated WebP width when asked for one, so phones do
// not download a multi-megapixel original for a chat tile. The size is
// whitelisted and the membership check above already passed.
$requestedSize = (int)($_GET['size'] ?? 0);
if (in_array($requestedSize, IMAGE_VARIANT_WIDTHS, true) && str_starts_with((string)($attachment['mime'] ?? ''), 'image/')) {
    $variant = upload_absolute_path(image_variant_relative_path($attachment['path'], $requestedSize));
    if (is_file($variant)) {
        $absolute = $variant;
        $attachment['mime'] = 'image/webp';
    }
}

$mime = (string)($attachment['mime'] ?? '');
$kind = chat_attachment_kind($mime);
if ($mime === '' || !isset(CHAT_ATTACHMENT_TYPES[$mime])) $mime = 'application/octet-stream';

$name = $attachment['name'] !== '' ? $attachment['name'] : 'attachment';
$fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'attachment';
$inline = !isset($_GET['download']) && in_array($kind, ['image', 'video', 'audio'], true);

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($absolute));
header('X-Content-Type-Options: nosniff');
// Even if a file is a polyglot or a document with active content, it cannot
// run as a page: no subresources, no scripts, sandboxed.
header("Content-Security-Policy: default-src 'none'; sandbox");
header('X-Frame-Options: DENY');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . $fallback . '"'
    . "; filename*=UTF-8''" . rawurlencode($name));
readfile($absolute);
