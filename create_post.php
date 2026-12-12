<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();
if (!rate_limit_attempt($pdo, 'post', 12, 3600, 'user:' . $user['id'])) {
    flash(rate_limit_message('posting'), 'error');
    redirect('index.php');
}

$content = trim((string)($_POST['content'] ?? ''));
$title = trim((string)($_POST['title'] ?? ''));
$postType = trim((string)($_POST['post_type'] ?? 'discussion'));
$categoryId = ($_POST['category_id'] ?? '') !== '' ? (int)$_POST['category_id'] : null;
$programmingLanguage = trim((string)($_POST['programming_language'] ?? ''));
$codeContent = trim((string)($_POST['code_content'] ?? ''));
$repositoryUrl = validate_url($_POST['repository_url'] ?? '');
$demoUrl = validate_url($_POST['demo_url'] ?? '');
$tags = trim((string)($_POST['tags'] ?? ''));
$visibility = normalise_visibility($_POST['visibility'] ?? 'public');
// A GIF chosen from the GIPHY picker; only giphy.com media is accepted.
$gifUrl = giphy_url((string)($_POST['gif_url'] ?? ''));
if (trim((string)($_POST['gif_url'] ?? '')) !== '' && $gifUrl === null) {
    flash('That GIF could not be attached. Pick one from the GIF picker.', 'error');
    redirect('index.php');
}

// Poll answers arrive as poll_option[]; blank slots are ignored so the two
// default rows can stay untouched when a shorter poll is posted. The option
// images arrive in poll_option_image[] and keep the same index, so each
// picture stays with the text it was picked for.
$rawPollOptions = (array)($_POST['poll_option'] ?? []);
$pollOptions = array_values(array_filter(array_map(
    static fn($option): string => trim((string)$option),
    $rawPollOptions
), static fn(string $option): bool => $option !== ''));
$pollEndsRaw = trim((string)($_POST['poll_ends_at'] ?? ''));
$pollEndsAt = null;

$allowedTypes = ['discussion', 'question', 'snippet', 'project', 'poll'];
if (!in_array($postType, $allowedTypes, true)) $postType = 'discussion';

// Styled Unicode letters are refused in every text field, so every post reads
// in one normal font. Poll choices and the snippet language are checked too.
if (styled_text_field([
    'content' => $content,
    'title' => $title,
    'tags' => $tags,
    'programming_language' => $programmingLanguage,
    'poll_option' => $rawPollOptions,
]) !== null) {
    flash(STYLED_TEXT_MESSAGE, 'error');
    redirect('index.php');
}

// Limits shared by every type (snippet descriptions are optional but capped too).
if (mb_strlen($content) > 10000) { flash('Post content too long (max 10,000 chars).', 'error'); redirect('index.php'); }
if (mb_strlen($tags) > 500) { flash('Topics are too long (max 500 chars).', 'error'); redirect('index.php'); }

// Validate based on type
switch ($postType) {
    case 'question':
        if ($title === '' || mb_strlen($title) > 160) { flash('Question title is required (max 160 chars).', 'error'); redirect('index.php'); }
        if ($content === '' || mb_strlen($content) > 10000) { flash('Question details required (max 10,000 chars).', 'error'); redirect('index.php'); }
        break;
    case 'snippet':
        if ($title === '' || mb_strlen($title) > 160) { flash('Snippet title is required (max 160 chars).', 'error'); redirect('index.php'); }
        if ($codeContent === '' || mb_strlen($codeContent) > 20000) { flash('Code content is required (max 20,000 chars).', 'error'); redirect('index.php'); }
        if ($programmingLanguage === '' || mb_strlen($programmingLanguage) > 50) { flash('Programming language required.', 'error'); redirect('index.php'); }
        break;
    case 'project':
        if ($title === '' || mb_strlen($title) > 160) { flash('Project title is required (max 160 chars).', 'error'); redirect('index.php'); }
        if ($content === '' || mb_strlen($content) > 10000) { flash('Project description required (max 10,000 chars).', 'error'); redirect('index.php'); }
        break;
    case 'poll':
        if ($title === '' || mb_strlen($title) > 160) { flash('A poll needs a question (max 160 chars).', 'error'); redirect('index.php'); }
        if (mb_strlen($content) > 10000) { flash('Poll details too long (max 10,000 chars).', 'error'); redirect('index.php'); }
        if (count($pollOptions) < 2 || count($pollOptions) > 6) { flash('A poll needs between 2 and 6 options.', 'error'); redirect('index.php'); }
        foreach ($pollOptions as $pollOption) {
            if (mb_strlen($pollOption) > 120) { flash('Poll options can be at most 120 characters.', 'error'); redirect('index.php'); }
        }
        if (count(array_unique($pollOptions)) !== count($pollOptions)) { flash('Poll options have to be different from each other.', 'error'); redirect('index.php'); }
        if ($pollEndsRaw !== '') {
            $pollEndsTime = strtotime($pollEndsRaw . ' 23:59:59');
            if ($pollEndsTime === false) { flash('That poll end date is not valid.', 'error'); redirect('index.php'); }
            if ($pollEndsTime <= time()) { flash('A poll has to end in the future.', 'error'); redirect('index.php'); }
            $pollEndsAt = date('Y-m-d H:i:s', $pollEndsTime);
        }
        break;
    default: // discussion
        if ($content === '' || mb_strlen($content) > 10000) { flash('Post content required (max 10,000 chars).', 'error'); redirect('index.php'); }
        if (mb_strlen($title) > 160) { flash('Title too long (max 160 chars).', 'error'); redirect('index.php'); }
}

try {
    // The first image is the cover (posts.image); save_post_images stores the rest.
    $imagePaths = upload_images('images');
    $image = $imagePaths[0] ?? null;
    // Option images are checked before any file is stored; only polls use them.
    $pollOptionImages = [];
    if ($postType === 'poll') {
        $pollOptionFiles = uploaded_files_keyed('poll_option_image');
        $pollOptionExtensions = validate_poll_option_images($rawPollOptions, $pollOptionFiles);
        $pollOptionImages = store_poll_option_images($pollOptionFiles, $pollOptionExtensions);
    }
    if ($categoryId !== null) {
        $check = $pdo->prepare('SELECT id FROM categories WHERE id=?');
        $check->execute([$categoryId]);
        if (!$check->fetch()) $categoryId = null;
    }

    // Build INSERT with type-specific fields
    $fields = ['user_id', 'category_id', 'post_type', 'title', 'content', 'image', 'visibility'];
    $vals = [$user['id'], $categoryId, $postType, $title !== '' ? $title : null, $content, $image, $visibility];

    if ($postType === 'snippet') {
        $fields[] = 'programming_language';
        $fields[] = 'code_content';
        $vals[] = $programmingLanguage;
        $vals[] = $codeContent;
    }
    if ($postType === 'project') {
        $fields[] = 'repository_url';
        $fields[] = 'demo_url';
        $vals[] = $repositoryUrl;
        $vals[] = $demoUrl;
    }
    if ($postType === 'poll') {
        $fields[] = 'poll_ends_at';
        $vals[] = $pollEndsAt;
    }

    $placeholders = implode(',', array_fill(0, count($fields), '?'));
    $stmt = $pdo->prepare('INSERT INTO posts (' . implode(',', $fields) . ') VALUES (' . $placeholders . ')');
    $stmt->execute($vals);
    $postId = (int)$pdo->lastInsertId();
    save_post_images($pdo, $postId, $imagePaths);

    // The GIF rides in the gallery after the uploaded photos, so it needs no
    // cover slot and cannot become the post's og:image.
    if ($gifUrl !== null) {
        $gifPosition = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM post_images WHERE post_id = ?');
        $gifPosition->execute([$postId]);
        $pdo->prepare('INSERT INTO post_images (post_id, image_path, position) VALUES (?, ?, ?)')
            ->execute([$postId, $gifUrl, (int)$gifPosition->fetchColumn()]);
    }

    if ($postType === 'poll') {
        $optionStmt = $pdo->prepare('INSERT INTO poll_options (post_id, option_text, position, image_path) VALUES (?, ?, ?, ?)');
        $position = 0;
        foreach ($rawPollOptions as $index => $rawPollOption) {
            $pollOption = trim((string)$rawPollOption);
            if ($pollOption === '') continue;
            $optionStmt->execute([$postId, $pollOption, $position++, $pollOptionImages[$index] ?? null]);
        }
    }

    // Tags
    if ($tags !== '') sync_post_tags($pdo, $postId, $tags);

    // People named with @ in the post are notified about it.
    notify_mentions($pdo, $content, (int)$user['id'], $postId);

    flash('Your ' . $postType . ' has been published.');
} catch (Throwable $e) {
    flash($e instanceof RuntimeException ? $e->getMessage() : 'Could not publish your post.', 'error');
}
redirect('index.php');