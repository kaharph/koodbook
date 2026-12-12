<?php
declare(strict_types=1);

/**
 * Koodbook regression checks.
 *
 * Run from the project root while Apache/MySQL are available:
 *   php tests/run.php
 *
 * Override the site URL with:
 *   KOODBOOK_TEST_URL=http://localhost/koodbook php tests/run.php
 *
 * The script creates its own temporary post, comments and user, then removes
 * them in a finally block.
 */

// These checks read tokens from the development mail log, so force the log
// transport even when .env configures a real relay such as Brevo.
putenv('KOODBOOK_MAIL=log');
// Email links are absolute; pin the origin so they point at the test site.
putenv('KOODBOOK_APP_URL=' . rtrim(getenv('KOODBOOK_TEST_URL') ?: 'http://localhost/koodbook', '/'));

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/functions.php';

$baseUrl = rtrim(getenv('KOODBOOK_TEST_URL') ?: 'http://localhost/koodbook', '/');
$tmpCookie = tempnam(sys_get_temp_dir(), 'koodbook-test-cookie-');
$passed = 0;
$failed = 0;
$postId = 0;
$createdPostId = 0;
$tempUserId = 0;
$rootId = 0;
$lastReplyId = 0;
$notificationPostId = 0;
$removalPostId = 0;
$removalId = 0;
$collapsePostId = 0;
$imageFixture = '';
$backfillFolder = '';
$seoQuestionId = 0;
$fixUserIds = [];
$capTagSlug = '';
$regressionGroupId = 0;
$snippetFilterPostId = 0;

function t_assert(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS  {$label}\n";
    } else {
        $failed++;
        echo "FAIL  {$label}\n";
    }
}

/** @return array{status:int,headers:string,body:string} */
function t_request(string $url, array $options = [], ?string $cookie = null): array
{
    $ch = curl_init($url);
    $curlOptions = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
    ];
    if ($cookie !== null) {
        $curlOptions[CURLOPT_COOKIEJAR] = $cookie;
        $curlOptions[CURLOPT_COOKIEFILE] = $cookie;
    }
    if (!empty($options['headers'])) {
        $curlOptions[CURLOPT_HTTPHEADER] = $options['headers'];
    }
    if (isset($options['post'])) {
        $curlOptions[CURLOPT_POST] = true;
        if (!empty($options['files'])) {
            // A multipart body: the fields plus one uploaded file per key.
            $fields = [];
            foreach ($options['post'] as $key => $value) {
                if (is_array($value)) {
                    foreach ($value as $index => $item) $fields[$key . '[' . $index . ']'] = $item;
                } else {
                    $fields[$key] = $value;
                }
            }
            foreach ($options['files'] as $key => $file) {
                $fields[$key] = new CURLFile($file['path'], $file['type'] ?? 'image/png', $file['name'] ?? basename($file['path']));
            }
            $curlOptions[CURLOPT_POSTFIELDS] = $fields;
        } else {
            $curlOptions[CURLOPT_POSTFIELDS] = http_build_query($options['post']);
        }
    }
    curl_setopt_array($ch, $curlOptions);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if (!is_string($raw)) $raw = '';
    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
    ];
}

function t_csrf(string $html): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
}

function t_json(array $response): array
{
    $data = json_decode($response['body'], true);
    return is_array($data) ? $data : [];
}

function t_last_mail_token(string $file, string $needle): string
{
    $log = is_file($file) ? (string)file_get_contents($file) : '';
    preg_match_all('/' . preg_quote($needle, '/') . '\?token=([a-f0-9]{64})/', $log, $matches);
    return $matches[1] ? (string)end($matches[1]) : '';
}

try {
    // ----- Recovery: fixtures a killed run could not remove ----------------
    // Ctrl+C or a crash skips the finally block below, and the leftovers then
    // change counts the next run asserts on (a stale follower turns
    // "Following (1)" into "Following (2)"). Only rows at least two hours old
    // are touched, so a suite running right now keeps its own fixtures.
    $staleUsers = $pdo->query("SELECT id FROM users
        WHERE (email LIKE 'regression-%@example.com' OR name LIKE '\\_\\_regression%')
          AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)")->fetchAll(PDO::FETCH_COLUMN);
    if ($staleUsers) {
        $staleIn = implode(',', array_map('intval', $staleUsers));
        $pdo->exec("DELETE FROM follows WHERE follower_id IN ({$staleIn}) OR followed_id IN ({$staleIn})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$staleIn})");
    }
    $pdo->exec("DELETE FROM posts WHERE title LIKE '\\_\\_regression%' AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)");

    // ----- Fixtures: one page of 31 roots, plus a 12-reply thread ----------
    $title = '__regression_' . bin2hex(random_bytes(4));
    $stmt = $pdo->prepare('INSERT INTO posts (user_id, title, content) VALUES (?, ?, ?)');
    $stmt->execute([1, $title, 'Temporary regression-test post.']);
    $postId = (int)$pdo->lastInsertId();
    // InnoDB keeps new full-text entries in a memory cache until it is flushed,
    // so force the index to disk before the search assertions below.
    $pdo->query('OPTIMIZE TABLE posts')->fetchAll();

    $insertComment = $pdo->prepare('INSERT INTO comments (post_id, user_id, comment) VALUES (?, 1, ?)');
    $rootIds = [];
    for ($i = 1; $i <= 31; $i++) {
        $insertComment->execute([$postId, 'Root comment ' . $i]);
        $rootIds[] = (int)$pdo->lastInsertId();
    }
    $rootId = $rootIds[0];
    $replyStmt = $pdo->prepare('INSERT INTO comments (post_id, user_id, parent_comment_id, comment) VALUES (?, 1, ?, ?)');
    for ($i = 1; $i <= 12; $i++) {
        $replyStmt->execute([$postId, $rootId, 'Reply ' . $i]);
        $lastReplyId = (int)$pdo->lastInsertId();
    }

    $tempEmail = 'regression-' . bin2hex(random_bytes(4)) . '@example.com';
    $tempPassword = 'Regression123!';
    $userStmt = $pdo->prepare('INSERT INTO users (name, email, password) VALUES (?, ?, ?)');
    $userStmt->execute(['Regression Test', $tempEmail, password_hash($tempPassword, PASSWORD_DEFAULT)]);
    $tempUserId = (int)$pdo->lastInsertId();

    // Two unread likes give the notification center a digest to group.
    $otherUserStmt = $pdo->prepare('SELECT id FROM users WHERE id <> ? ORDER BY id LIMIT 1');
    $otherUserStmt->execute([$tempUserId]);
    $otherUserId = (int)$otherUserStmt->fetchColumn();
    if ($otherUserId > 0) {
        $notifyStmt = $pdo->prepare("INSERT INTO notifications (recipient_id, actor_id, type, post_id) VALUES (?, ?, 'like', ?)");
        $notifyStmt->execute([$tempUserId, 1, $postId]);
        $notifyStmt->execute([$tempUserId, $otherUserId, $postId]);
        $notificationPostId = $postId;
    }

    // ----- Shared comment loader and reply expansion ---------------------
    $pageOne = comment_thread_page($pdo, $postId, 1);
    t_assert(count($pageOne['roots']) === 30, 'first comment page contains 30 roots');
    t_assert($pageOne['totalPages'] === 2, '31 roots produce two comment pages');

    $pageTwo = comment_thread_page($pdo, $postId, 2);
    t_assert(count($pageTwo['roots']) === 1, 'second comment page contains the remaining root');
    t_assert(($pageTwo['roots'][0]['id'] ?? 0) === $rootId, 'second page contains the oldest root');
    t_assert(($pageTwo['replyCounts'][$rootId] ?? 0) === 12, 'reply counts include replies beyond the 10 preview');
    t_assert(count($pageTwo['repliesByParent'][$rootId] ?? []) === 10, 'reply preview is capped at 10');

    $expanded = comment_thread_page($pdo, $postId, 2, 30, $rootId);
    t_assert(count($expanded['repliesByParent'][$rootId] ?? []) === 12, 'expanded root shows all 12 replies');

    $locatedReply = comment_locate($pdo, $postId, $lastReplyId);
    t_assert(($locatedReply['page'] ?? 0) === 2, 'comment_locate finds the reply page');
    t_assert(($locatedReply['root_id'] ?? 0) === $rootId, 'comment_locate returns the reply root');

    ob_start();
    render_comment_section($pageTwo, ['id' => $postId, 'user_id' => 1], null, 'post');
    $pageTwoHtml = ob_get_clean();
    t_assert(str_contains($pageTwoHtml, 'data-comments-fallback'), 'server-rendered fallback is present');

    // Every comment and reply keeps its actions behind one options menu.
    $authorMenuHtml = '';
    ob_start();
    render_comment_section($pageTwo, ['id' => $postId, 'user_id' => 1], ['id' => 1, 'name' => 'Author', 'role' => 'admin'], 'post');
    $authorMenuHtml = (string) ob_get_clean();
    t_assert(substr_count($authorMenuHtml, 'aria-label="Comment options"') === 11
        && substr_count($authorMenuHtml, 'data-card-menu-panel') === 11
        && str_contains($authorMenuHtml, ' Edit</a>')
        && substr_count($authorMenuHtml, '<button class="card-menu-item" type="submit">') === 11,
        'every comment and reply carries the options menu with edit and pin');

    $otherMenuHtml = '';
    ob_start();
    render_comment_section($pageTwo, ['id' => $postId, 'user_id' => 1], ['id' => 999999, 'name' => 'Viewer', 'role' => 'admin'], 'post');
    $otherMenuHtml = (string) ob_get_clean();
    t_assert(substr_count($otherMenuHtml, 'report.php?type=comment') === 11 && !str_contains($otherMenuHtml, 'edit_comment.php'),
        'someone else\'s comments offer report instead of edit in the options menu');
    t_assert(str_contains($authorMenuHtml, 'data-reply-toggle="reply-form-' . $rootId . '"')
        && str_contains($authorMenuHtml, 'id="reply-form-' . $rootId . '"')
        && str_contains($authorMenuHtml, 'comment-reply-toggle'),
        'the reply form starts hidden behind a reply button');
    t_assert(!str_contains($pageTwoHtml, 'data-comments-pagination'), 'numbered comment pagination is absent');
    t_assert(str_contains($pageTwoHtml, 'View all 12 replies'), 'capped replies expose a view-all link');
    t_assert(str_contains($pageTwoHtml, 'all_replies=' . $rootId), 'view-all link carries the expanded root');

    ob_start();
    render_comment_section($expanded, ['id' => $postId, 'user_id' => 1], null, 'post');
    $expandedHtml = ob_get_clean();
    t_assert(substr_count($expandedHtml, 'class="comment-row reply-row"') === 12, 'expanded markup renders all replies');
    t_assert(str_contains($expandedHtml, 'Show fewer replies'), 'expanded thread offers a collapse link');

    // ----- HTTP comment endpoint and server-rendered pages ----------------
    $pageTwoResponse = t_request($baseUrl . '/post.php?id=' . $postId . '&page=2');
    t_assert($pageTwoResponse['status'] === 200, 'comment page 2 renders');
    t_assert(substr_count($pageTwoResponse['body'], 'class="comment-row reply-row"') === 10, 'page 2 starts with 10 reply previews');
    t_assert(str_contains($pageTwoResponse['body'], 'data-comments-fallback'), 'page 2 keeps the no-JS fallback');

    $expandedResponse = t_request($baseUrl . '/post.php?id=' . $postId . '&page=2&all_replies=' . $rootId);
    t_assert(substr_count($expandedResponse['body'], 'class="comment-row reply-row"') === 12, 'all_replies expands the HTTP page');

    $locatedResponse = t_request($baseUrl . '/post.php?id=' . $postId . '&comment_id=' . $lastReplyId);
    t_assert($locatedResponse['status'] === 200 && str_contains($locatedResponse['body'], 'id="comment-' . $lastReplyId . '"'), 'comment_id URL opens the page containing the target reply');

    $endpoint = t_request($baseUrl . '/comments_load.php?post_id=' . $postId . '&page=2&context=post');
    $endpointJson = t_json($endpoint);
    t_assert($endpoint['status'] === 200 && ($endpointJson['ok'] ?? false) === true, 'comment endpoint returns JSON');
    t_assert(($endpointJson['has_more'] ?? true) === false, 'comment endpoint reports the final page');
    t_assert(substr_count($endpointJson['html'] ?? '', 'class="thread-root"') === 1, 'comment endpoint returns the remaining root');

    $locateEndpoint = t_request($baseUrl . '/comments_load.php?post_id=' . $postId . '&comment_id=' . $lastReplyId . '&context=post');
    $locateJson = t_json($locateEndpoint);
    t_assert($locateEndpoint['status'] === 200 && ($locateJson['page'] ?? 0) === 2, 'locate endpoint returns the reply page');
    t_assert(($locateJson['root_id'] ?? 0) === $rootId, 'locate endpoint returns the reply root');

    $missing = t_request($baseUrl . '/comments_load.php?post_id=' . $postId . '&comment_id=999999999&context=post');
    t_assert($missing['status'] === 404, 'locate endpoint returns 404 for an unknown comment');

    $longCommentText = str_repeat('A long comment sentence. ', 30);
    $shortCommentHtml = comment_body_html('A short comment stays whole.');
    $longCommentHtml = comment_body_html($longCommentText);
    t_assert(!str_contains($shortCommentHtml, 'data-comment-long') && !str_contains($shortCommentHtml, 'data-comment-more'),
        'a short comment renders without a Show more control');
    t_assert(str_contains($longCommentHtml, 'data-comment-long="1"') && str_contains($longCommentHtml, 'data-comment-more')
        && str_contains($longCommentHtml, $longCommentText),
        'a long comment keeps its full text and gains a Show more control');

    // ----- Public pages and login/comment flow ---------------------------
    foreach (['index.php', 'questions.php', 'snippets.php', 'projects.php', 'developers.php'] as $publicPage) {
        $response = t_request($baseUrl . '/' . $publicPage);
        t_assert($response['status'] === 200, "public page {$publicPage} responds 200");
    }

    $questionsPage = t_request($baseUrl . '/questions.php');
    t_assert(str_contains($questionsPage['body'], 'id="posts"') && str_contains($questionsPage['body'], 'questions.php?filter=unanswered#posts'), 'question filter tabs link to the feed instead of the top of the page');

    $search = t_request($baseUrl . '/search.php?q=' . urlencode($title) . '&type=all&sort=relevance');
    t_assert($search['status'] === 200 && str_contains($search['body'], $title), 'search finds a matching post');
    $prefixSearch = t_request($baseUrl . '/search.php?q=' . urlencode(mb_substr($title, 0, 13)) . '&type=all');
    // The match is highlighted, so check the unique tail rather than the whole title.
    t_assert($prefixSearch['status'] === 200 && str_contains($prefixSearch['body'], mb_substr($title, -8)), 'search matches an unfinished word by prefix');
    $strictSearch = t_request($baseUrl . '/search.php?q=' . urlencode($title . ' zzzzmissingword') . '&type=all');
    t_assert($strictSearch['status'] === 200 && str_contains($strictSearch['body'], 'No results for'), 'search requires every word instead of any one of them');
    $shortSearch = t_request($baseUrl . '/search.php?q=go&type=all');
    t_assert($shortSearch['status'] === 200 && str_contains($shortSearch['body'], 'result'), 'a word too short to index still searches instead of failing');

    // ----- Post cards: the card itself opens the post ---------------------
    $cardStmt = $pdo->prepare('SELECT p.*, u.name AS author_name, u.profile_picture AS author_picture,
            u.headline AS author_headline, u.role AS author_role,
            0 AS like_count, 0 AS comment_count, 0 AS answer_count,
            0 AS liked_by_me, 0 AS bookmarked_by_me
        FROM posts p JOIN users u ON u.id = p.user_id WHERE p.id = ?');
    $cardStmt->execute([$postId]);
    $cardRow = $cardStmt->fetch();
    ob_start();
    render_post_card($cardRow, null);
    $cardHtml = ob_get_clean();
    t_assert(str_contains($cardHtml, 'post-card-link') && str_contains($cardHtml, 'post.php?id=' . $postId)
        && !str_contains($cardHtml, '>Read post<') && !str_contains($cardHtml, '>Read more<'),
        'a short post card is opened by clicking it, with no read link');
    ob_start();
    render_post_card(array_merge($cardRow, ['content' => str_repeat('A long paragraph for the card. ', 40)]), null);
    $longCardHtml = ob_get_clean();
    t_assert(str_contains($longCardHtml, '>Read more<') && !str_contains($longCardHtml, '>Read post<'),
        'a post too long for the card offers read more');

    $loginPage = t_request($baseUrl . '/login.php', [], $tmpCookie);
    $loginToken = t_csrf($loginPage['body']);
    t_assert($loginToken !== '', 'login page provides a CSRF token');
    $login = t_request($baseUrl . '/login.php', ['post' => [
        'csrf_token' => $loginToken,
        'email' => $tempEmail,
        'password' => $tempPassword,
    ]], $tmpCookie);
    t_assert($login['status'] === 302 && str_contains($login['headers'], 'index.php'), 'temporary user can log in');

    // A fresh account is unconfirmed: the site keeps it on the verification screen.
    $gated = t_request($baseUrl . '/index.php', [], $tmpCookie);
    t_assert($gated['status'] === 302 && str_contains($gated['headers'], 'verify_required.php'), 'unverified account is redirected to the verification screen');
    $gatedProfile = t_request($baseUrl . '/profile.php?id=' . $tempUserId, [], $tmpCookie);
    t_assert($gatedProfile['status'] === 302, 'unverified account cannot open a profile');
    $holding = t_request($baseUrl . '/verify_required.php', [], $tmpCookie);
    t_assert($holding['status'] === 200 && str_contains($holding['body'], 'Confirm your email address'), 'verification screen renders for the unverified account');
    t_assert(str_contains($holding['body'], 'Wrong address?') && str_contains($holding['body'], 'name="new_email"'), 'verification screen offers to correct a mistyped address');
    $badFix = t_request($baseUrl . '/verify_required.php', ['post' => [
        'csrf_token' => t_csrf($holding['body']),
        'action' => 'email',
        'new_email' => 'regression-typo-' . bin2hex(random_bytes(4)) . '@example.com',
        'current_password' => 'not-the-current-password',
    ]], $tmpCookie);
    t_assert($badFix['status'] === 200 && str_contains($badFix['body'], 'Current password is incorrect.'), 'address correction rejects a wrong password');
    $stillUnverified = $pdo->prepare('SELECT email, email_verified_at FROM users WHERE id = ?');
    $stillUnverified->execute([$tempUserId]);
    $stillUnverifiedRow = $stillUnverified->fetch();
    t_assert(($stillUnverifiedRow['email'] ?? '') === $tempEmail && empty($stillUnverifiedRow['email_verified_at']), 'a failed correction changes nothing');

    // Verifying the address sends a new, empty profile into the setup wizard.
    t_assert(issue_email_verification($pdo, $tempUserId), 'the new account can be sent a verification link');
    $newAccountToken = t_last_mail_token(mail_log_path(), 'verify_email.php');
    $verifyClick = t_request($baseUrl . '/verify_email.php?token=' . urlencode($newAccountToken), [], $tmpCookie);
    t_assert($verifyClick['status'] === 302 && str_contains($verifyClick['headers'], 'profile_setup.php'), 'a newly verified account is sent to the profile setup wizard');

    // The remaining checks exercise a member who has confirmed the address.
    $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = ?')->execute([$tempUserId]);

    // Only now is the account discoverable through user search.
    $developerSearch = t_request($baseUrl . '/search.php?q=Regression&type=users&sort=newest');
    t_assert($developerSearch['status'] === 200 && str_contains($developerSearch['body'], '<mark>Regression</mark>'), 'developer search finds and highlights a matching user');
    t_assert(str_contains($developerSearch['body'], 'class="name-row"') && str_contains($developerSearch['body'], 'developer-name'),
        'developer search results use the shared name row and label style');

    $editProfile = t_request($baseUrl . '/edit_profile.php', [], $tmpCookie);
    t_assert($editProfile['status'] === 200, 'authenticated user can open edit profile');
    t_assert(str_contains($editProfile['body'], 'profile-editor') && str_contains($editProfile['body'], 'name="banner_picture"') && str_contains($editProfile['body'], 'data-banner-input'), 'profile editor offers a header picker');
    t_assert(str_contains($editProfile['body'], 'data-count-for="bio"') && str_contains($editProfile['body'], 'enctype="multipart/form-data"'), 'profile editor counts bio characters and accepts uploads');
    t_assert(str_contains($editProfile['body'], 'data-crop="circle"') && str_contains($editProfile['body'], 'data-crop="rect"'), 'profile photo and header ask for their crop preset');
    t_assert(str_contains($editProfile['body'], 'assets/image-editor.js'), 'the image editor script is loaded for cropping');
    $editorScript = (string) file_get_contents(__DIR__ . '/../assets/image-editor.js');
    t_assert(str_contains($editorScript, 'data-editor-original') && str_contains($editorScript, 'function restoreOriginal'), 'the crop editor can restore the original image after a crop');
    t_assert(str_contains($editorScript, "createElement('dialog')") && str_contains($editorScript, 'showModal'), 'the crop editor opens in the top layer so it covers the new-post dialog');
    t_assert(str_contains($editProfile['body'], 'data-avatar-edit') && str_contains($editProfile['body'], 'data-banner-edit'), 'profile editor can reopen the cropper for the photo and header');

    // ----- Guided profile setup ------------------------------------------
    $setupPage = t_request($baseUrl . '/profile_setup.php', [], $tmpCookie);
    $setupToken = t_csrf($setupPage['body']);
    t_assert($setupPage['status'] === 200 && str_contains($setupPage['body'], 'setup-progress') && str_contains($setupPage['body'], 'Add header photo'), 'setup wizard starts with the photo step');
    t_assert(str_contains($setupPage['body'], 'data-crop="circle"') && str_contains($setupPage['body'], 'data-crop="rect"'), 'setup wizard crops photos with the same presets');
    t_assert(str_contains($setupPage['body'], 'data-avatar-edit') && str_contains($setupPage['body'], 'data-banner-edit'), 'setup wizard can reopen the cropper for the photo and header');
    $setupName = (string)$pdo->query('SELECT name FROM users WHERE id = ' . (int)$tempUserId)->fetchColumn();
    $setupAbout = t_request($baseUrl . '/profile_setup.php', ['post' => [
        'csrf_token' => $setupToken,
        'step' => 2,
        'name' => $setupName,
        'headline' => 'Backend developer',
        'bio' => 'Building small tools.',
    ]], $tmpCookie);
    t_assert($setupAbout['status'] === 302, 'setup step two saves and advances');
    $setupRow = $pdo->prepare('SELECT headline, bio FROM users WHERE id = ?');
    $setupRow->execute([$tempUserId]);
    $setupRow = $setupRow->fetch();
    t_assert(($setupRow['headline'] ?? '') === 'Backend developer' && ($setupRow['bio'] ?? '') === 'Building small tools.', 'setup step two stores headline and bio');
    $setupLinks = t_request($baseUrl . '/profile_setup.php?step=3', [], $tmpCookie);
    $setupLinksToken = t_csrf($setupLinks['body']);
    $setupFinish = t_request($baseUrl . '/profile_setup.php', ['post' => [
        'csrf_token' => $setupLinksToken,
        'step' => 3,
        'location' => 'Lisbon, PT',
        'website_url' => 'https://example.com',
        'github_url' => '',
        'skills' => 'PHP, MySQL',
    ]], $tmpCookie);
    t_assert($setupFinish['status'] === 302, 'setup step three finishes the flow');
    $setupMeta = $pdo->prepare('SELECT name, headline, bio, location FROM users WHERE id = ?');
    $setupMeta->execute([$tempUserId]);
    $setupMetaRow = $setupMeta->fetch() ?: [];
    t_assert(($setupMetaRow['location'] ?? '') === 'Lisbon, PT', 'setup step three stores the links');
    t_assert(($setupMetaRow['name'] ?? '') === $setupName
        && ($setupMetaRow['headline'] ?? '') === 'Backend developer'
        && ($setupMetaRow['bio'] ?? '') === 'Building small tools.', 'setup step three keeps the text saved by step two');
    $setupSkills = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id = ? ORDER BY skill_name');
    $setupSkills->execute([$tempUserId]);
    t_assert($setupSkills->fetchAll(PDO::FETCH_COLUMN) === ['MySQL', 'PHP'], 'setup step three rewrites the skill list');

    // Setup runs once: a profile that now has content stays on the feed.
    t_assert(issue_email_verification($pdo, $tempUserId), 'a repeat verification link can be issued');
    $againToken = t_last_mail_token(mail_log_path(), 'verify_email.php');
    $againVerify = t_request($baseUrl . '/verify_email.php?token=' . urlencode($againToken), [], $tmpCookie);
    t_assert($againVerify['status'] === 200 && str_contains($againVerify['body'], 'Email confirmed'), 'a filled-in profile is not sent back to the setup wizard');

    // ----- Header image on the public profile ----------------------------
    $bannerRelative = 'uploads/__regression_banner_' . bin2hex(random_bytes(4)) . '.jpg';
    file_put_contents(upload_absolute_path($bannerRelative), 'banner-fixture');
    t_assert(upload_is_present($bannerRelative) && str_contains(responsive_image_tag($bannerRelative, 'Header'), $bannerRelative), 'a header image that exists on disk renders');
    @unlink(upload_absolute_path($bannerRelative));
    t_assert(!upload_is_present($bannerRelative) && responsive_image_tag($bannerRelative, 'Header') === '', 'a lost upload renders nothing');
    t_assert(upload_is_present('https://media.giphy.com/x.gif') && avatar_html('uploads/__regression_gone.jpg', 'A') !== '' && str_contains(avatar_html('uploads/__regression_gone.jpg', 'A'), 'default-avatar.svg'), 'a remote link still counts as present and a lost avatar falls back to the default picture');
    $pdo->prepare('UPDATE users SET banner_picture = ? WHERE id = ?')->execute([$bannerRelative, $tempUserId]);
    $bannerProfile = t_request($baseUrl . '/profile.php?id=' . $tempUserId);
    t_assert(!str_contains($bannerProfile['body'], 'profile-banner') && !str_contains($bannerProfile['body'], '__regression_banner'), 'a missing header file leaves no empty banner behind');
    t_assert(str_contains($bannerProfile['body'], 'id="posts"') && str_contains($bannerProfile['body'], '#posts'), 'profile tabs link to the feed instead of the top of the page');

    // ----- The editor saves through the shared profile helper -------------
    $editorPage = t_request($baseUrl . '/edit_profile.php', [], $tmpCookie);
    $editorPost = t_request($baseUrl . '/edit_profile.php', ['post' => [
        'csrf_token' => t_csrf($editorPage['body']),
        'name' => $setupName,
        'headline' => 'Edited headline',
        'bio' => 'Edited bio.',
        'location' => 'Porto, PT',
        'website_url' => 'https://example.org',
        'github_url' => '',
        'skills' => 'PHP, Testing',
    ]], $tmpCookie);
    t_assert($editorPost['status'] === 302, 'profile editor saves and redirects');
    $editorRow = $pdo->prepare('SELECT headline, location, banner_picture FROM users WHERE id = ?');
    $editorRow->execute([$tempUserId]);
    $editorRow = $editorRow->fetch();
    t_assert(($editorRow['headline'] ?? '') === 'Edited headline' && ($editorRow['location'] ?? '') === 'Porto, PT', 'profile editor stores the text fields');
    t_assert(($editorRow['banner_picture'] ?? '') === $bannerRelative, 'a text-only edit keeps the header image');
    $editorSkills = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id = ? ORDER BY skill_name');
    $editorSkills->execute([$tempUserId]);
    t_assert($editorSkills->fetchAll(PDO::FETCH_COLUMN) === ['PHP', 'Testing'], 'profile editor rewrites the skill list');

    $indexPage = t_request($baseUrl . '/index.php', [], $tmpCookie);
    $indexToken = t_csrf($indexPage['body']);
    t_assert(str_contains($indexPage['body'], 'aria-label="Phone navigation"') && str_contains($indexPage['body'], 'tabbar-create'), 'the phone tab bar and its Create action render on a normal page');
    $chatTabs = t_request($baseUrl . '/messages.php', [], $tmpCookie);
    t_assert(!str_contains($chatTabs['body'], 'aria-label="Phone navigation"'), 'the chat page leaves the phone tab bar out, so its composer keeps the bottom');
    t_assert(str_contains($indexPage['body'], 'Discover Koodbook') && str_contains($indexPage['body'], 'data-feed-suggested') && str_contains($indexPage['body'], 'Popular with the community'), 'an account with no posts or follows sees ranked community posts instead of a blank feed');
    t_assert(str_contains($indexPage['body'], 'Developers to follow') && str_contains($indexPage['body'], 'side-person') && str_contains($indexPage['body'], 'See all developers'), 'feed sidebar suggests developers to follow');

    // ----- Developer suggestions rank contribution over audience ----------
    $fixtureUser = function (string $label) use ($pdo, &$fixUserIds): int {
        $insert = $pdo->prepare('INSERT INTO users (name, email, password, email_verified_at, headline) VALUES (?, ?, ?, NOW(), ?)');
        $insert->execute([
            '__regression_' . $label,
            'regression-suggest-' . $label . '-' . bin2hex(random_bytes(5)) . '@example.com',
            password_hash('fixture-password', PASSWORD_DEFAULT),
            'Fixture ' . $label,
        ]);
        $id = (int)$pdo->lastInsertId();
        $fixUserIds[] = $id;
        return $id;
    };
    $helperId = $fixtureUser('helpful');
    $quietId = $fixtureUser('quiet');
    $askerId = $fixtureUser('asker');
    $fanId = $fixtureUser('fan');
    $fixtureFanId = $fixtureUser('fan2');

    // The quiet account has audience but no engagement; the helpful one has one
    // accepted answer, votes on two answers and fewer followers.
    $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content) VALUES (?, 'discussion', ?, 'Fixture discussion body.')")
        ->execute([$quietId, '__regression_quiet_' . bin2hex(random_bytes(4))]);
    $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content) VALUES (?, 'question', ?, 'Fixture question body.')")
        ->execute([$askerId, '__regression_question_' . bin2hex(random_bytes(4))]);
    $fixtureQuestionId = (int)$pdo->lastInsertId();
    $answerInsert = $pdo->prepare('INSERT INTO answers (question_post_id, user_id, body) VALUES (?, ?, ?)');
    $answerInsert->execute([$fixtureQuestionId, $helperId, 'Fixture helpful answer one.']);
    $fixtureAnswerId = (int)$pdo->lastInsertId();
    $answerInsert->execute([$fixtureQuestionId, $helperId, 'Fixture helpful answer two.']);
    $fixtureAnswerTwoId = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE posts SET accepted_answer_id = ? WHERE id = ?')->execute([$fixtureAnswerId, $fixtureQuestionId]);
    $questionCard = t_request($baseUrl . '/questions.php?q=' . urlencode('__regression_question'));
    t_assert($questionCard['status'] === 200
        && preg_match('/class="post-card-link" href="[^"]*question\.php\?id=' . $fixtureQuestionId . '"/', $questionCard['body']) === 1,
        'a question card opens the question when the card itself is clicked');
    $voteInsert = $pdo->prepare('INSERT IGNORE INTO answer_votes (answer_id, user_id) VALUES (?, ?)');
    foreach ([$askerId, $fanId] as $voter) {
        $voteInsert->execute([$fixtureAnswerId, $voter]);
        $voteInsert->execute([$fixtureAnswerTwoId, $voter]);
    }
    $followInsert = $pdo->prepare('INSERT IGNORE INTO follows (follower_id, followed_id) VALUES (?, ?)');
    $followInsert->execute([$helperId, $quietId]);
    $followInsert->execute([$askerId, $quietId]);
    $followInsert->execute([$fixtureFanId, $quietId]);
    $followInsert->execute([$fanId, $helperId]);

    $viewerStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $viewerStmt->execute([$tempUserId]);
    $viewerRow = $viewerStmt->fetch();

    $rankedDevs = suggested_developers($pdo, $viewerRow, 24);
    $rankedPositions = [];
    foreach ($rankedDevs as $position => $dev) $rankedPositions[(int)$dev['id']] = $position;
    $quietDev = null;
    foreach ($rankedDevs as $dev) if ((int)$dev['id'] === $quietId) $quietDev = $dev;
    t_assert($quietDev !== null && (int)$quietDev['followers_count'] === 3, 'suggestion fixture gives the quiet account more followers');
    t_assert(isset($rankedPositions[$helperId], $rankedPositions[$quietId]) && $rankedPositions[$helperId] < $rankedPositions[$quietId], 'helpful contributions outrank a bigger follower count');
    t_assert(!isset($rankedPositions[$tempUserId]), 'developer suggestions never include the viewer');
    t_assert($quietDev !== null && (int)$quietDev['posts_count'] === 1 && (int)$quietDev['answers_given'] === 0, 'suggestion rows expose the signals they were ranked on');

    $followInsert->execute([$tempUserId, $helperId]);
    $afterFollowIds = array_map(static fn($dev) => (int)$dev['id'], suggested_developers($pdo, $viewerRow, 24));
    t_assert(!in_array($helperId, $afterFollowIds, true), 'already-followed developers drop out of the suggestions');

    $guestRanked = suggested_developers($pdo, null, 24);
    t_assert(count($guestRanked) > 1 && $guestRanked[0]['score'] >= $guestRanked[1]['score'], 'guests get the same ranking without viewer signals');
    $createdTitle = '__regression_created_' . bin2hex(random_bytes(4));
    $createPost = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'discussion',
        'title' => $createdTitle,
        'content' => 'Regression-created discussion post.',
    ]], $tmpCookie);
    t_assert($createPost['status'] === 302, 'authenticated user can create a discussion post');
    $createdStmt = $pdo->prepare('SELECT id FROM posts WHERE user_id = ? AND title = ?');
    $createdStmt->execute([$tempUserId, $createdTitle]);
    $createdPostId = (int)$createdStmt->fetchColumn();
    t_assert($createdPostId > 0, 'created discussion post is stored');
    $longTopics = str_repeat('a', 501);
    $overLimitPost = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'discussion',
        'content' => 'Topics beyond the limit are rejected.',
        'tags' => $longTopics,
    ]], $tmpCookie);
    $overLimitStmt = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE user_id = ? AND content = 'Topics beyond the limit are rejected.'");
    $overLimitStmt->execute([$tempUserId]);
    t_assert($overLimitPost['status'] === 302 && (int)$overLimitStmt->fetchColumn() === 0,
        'a post whose topics exceed 500 characters is rejected');

    // ----- Polls: composer, single choice, changeable until it closes -----
    $pollQuestion = '__regression_poll_' . bin2hex(random_bytes(4));
    $pollCreate = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'poll',
        'title' => $pollQuestion,
        'content' => 'Which one should we build next?',
        'poll_option' => ['Option one', 'Option two', 'Option three'],
        'poll_ends_at' => date('Y-m-d', time() + 86400 * 3),
    ]], $tmpCookie);
    $pollStmt = $pdo->prepare('SELECT id, poll_ends_at FROM posts WHERE user_id = ? AND title = ?');
    $pollStmt->execute([$tempUserId, $pollQuestion]);
    $pollRow = $pollStmt->fetch();
    $pollId = (int)($pollRow['id'] ?? 0);
    t_assert($pollCreate['status'] === 302 && $pollId > 0 && !empty($pollRow['poll_ends_at']),
        'a poll post is stored with its end date');
    $pollOptionStmt = $pdo->prepare('SELECT id, option_text FROM poll_options WHERE post_id = ? ORDER BY position, id');
    $pollOptionStmt->execute([$pollId]);
    $pollOptions = $pollOptionStmt->fetchAll();
    t_assert(count($pollOptions) === 3 && $pollOptions[0]['option_text'] === 'Option one' && $pollOptions[2]['option_text'] === 'Option three',
        'a poll keeps its options in the order they were written');

    $tooFewPolls = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'poll',
        'title' => '__regression_poll_one_' . bin2hex(random_bytes(4)),
        'poll_option' => ['Only option'],
    ]], $tmpCookie);
    $tooManyPolls = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'poll',
        'title' => '__regression_poll_many_' . bin2hex(random_bytes(4)),
        'poll_option' => ['A', 'B', 'C', 'D', 'E', 'F', 'G'],
    ]], $tmpCookie);
    $rejectedPolls = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE user_id = ? AND title LIKE '__regression_poll_one_%' OR user_id = ? AND title LIKE '__regression_poll_many_%'");
    $rejectedPolls->execute([$tempUserId, $tempUserId]);
    t_assert($tooFewPolls['status'] === 302 && $tooManyPolls['status'] === 302 && (int)$rejectedPolls->fetchColumn() === 0,
        'polls outside two to six options are rejected');

    $pollPage = t_request($baseUrl . '/post.php?id=' . $pollId, [], $tmpCookie);
    t_assert(str_contains($pollPage['body'], 'id="poll-' . $pollId . '"')
        && substr_count($pollPage['body'], 'name="option_id"') === 3
        && !str_contains($pollPage['body'], 'poll-result'),
        'an unvoted poll shows its options instead of the results');
    $pollToken = t_csrf($pollPage['body']);

    $firstVote = t_request($baseUrl . '/poll_vote.php', ['post' => [
        'csrf_token' => $pollToken,
        'post_id' => $pollId,
        'option_id' => (int)$pollOptions[0]['id'],
        'return_to' => 'post.php?id=' . $pollId,
    ]], $tmpCookie);
    $voteCountStmt = $pdo->prepare('SELECT COUNT(*) FROM poll_votes WHERE post_id = ? AND user_id = ?');
    $voteCountStmt->execute([$pollId, $tempUserId]);
    $votedPage = t_request($baseUrl . '/post.php?id=' . $pollId, [], $tmpCookie);
    t_assert($firstVote['status'] === 302 && (int)$voteCountStmt->fetchColumn() === 1
        && str_contains($votedPage['body'], 'poll-result') && str_contains($votedPage['body'], 'Your vote')
        && str_contains($votedPage['body'], 'Change vote'),
        'voting stores one choice and swaps the options for the results');

    $secondVote = t_request($baseUrl . '/poll_vote.php', ['post' => [
        'csrf_token' => $pollToken,
        'post_id' => $pollId,
        'option_id' => (int)$pollOptions[1]['id'],
        'return_to' => 'post.php?id=' . $pollId,
    ]], $tmpCookie);
    $storedVoteStmt = $pdo->prepare('SELECT option_id FROM poll_votes WHERE post_id = ? AND user_id = ?');
    $storedVoteStmt->execute([$pollId, $tempUserId]);
    $storedVotes = $storedVoteStmt->fetchAll();
    t_assert($secondVote['status'] === 302 && count($storedVotes) === 1
        && (int)$storedVotes[0]['option_id'] === (int)$pollOptions[1]['id'],
        'a second vote replaces the first one while the poll is open');

    // ----- Poll option images: one picture per option, checked before storage
    $optionPng = sys_get_temp_dir() . '/koodbook_poll_' . bin2hex(random_bytes(4)) . '.png';
    $optionFake = sys_get_temp_dir() . '/koodbook_poll_' . bin2hex(random_bytes(4)) . '.png';
    // A tiny real PNG, written from its bytes so the check needs no GD.
    file_put_contents($optionPng, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));
    file_put_contents($optionFake, '<?php echo "not an image"; ?>');

    $optionPollQuestion = '__regression_poll_image_' . bin2hex(random_bytes(4));
    $optionPoll = t_request($baseUrl . '/create_post.php', [
        'post' => [
            'csrf_token' => $indexToken,
            'post_type' => 'poll',
            'title' => $optionPollQuestion,
            'poll_option' => ['With a picture', 'Plain text'],
        ],
        'files' => ['poll_option_image[0]' => ['path' => $optionPng, 'type' => 'image/png', 'name' => 'option.png']],
    ], $tmpCookie);
    $optionPollStmt = $pdo->prepare('SELECT p.id, o.option_text, o.image_path FROM posts p JOIN poll_options o ON o.post_id = p.id WHERE p.user_id = ? AND p.title = ? ORDER BY o.position, o.id');
    $optionPollStmt->execute([$tempUserId, $optionPollQuestion]);
    $optionPollRows = $optionPollStmt->fetchAll();
    $optionImagePath = (string)($optionPollRows[0]['image_path'] ?? '');
    $optionImageFile = $optionImagePath !== '' ? t_request($baseUrl . '/' . $optionImagePath) : ['status' => 0, 'headers' => '', 'body' => ''];
    t_assert($optionPoll['status'] === 302 && count($optionPollRows) === 2
        && preg_match('/^uploads\/[a-f0-9]{32}\.png$/', $optionImagePath) === 1
        && $optionPollRows[1]['image_path'] === null
        && $optionImageFile['status'] === 200 && str_contains($optionImageFile['headers'], 'image/png'),
        'a poll option image is stored under a random name, keeps its PNG type, and stays with its own option');

    $optionPollPage = t_request($baseUrl . '/post.php?id=' . (int)($optionPollRows[0]['id'] ?? 0), [], $tmpCookie);
    t_assert(str_contains($optionPollPage['body'], 'poll-option-image') && $optionImagePath !== ''
        && str_contains($optionPollPage['body'], $optionImagePath),
        'the poll shows the option image before voting');

    $optionPollId = (int)($optionPollRows[0]['id'] ?? 0);
    $editPollToken = t_csrf(t_request($baseUrl . '/edit_post.php?id=' . $optionPollId, [], $tmpCookie)['body']);
    $editKeep = t_request($baseUrl . '/edit_post.php?id=' . $optionPollId, [
        'post' => [
            'csrf_token' => $editPollToken,
            'post_id' => $optionPollId,
            'post_type' => 'poll',
            'title' => $optionPollQuestion,
            'poll_option' => ['With a picture', 'Plain text'],
            'poll_option_image_existing' => [$optionImagePath, ''],
        ],
    ], $tmpCookie);
    $keepStmt = $pdo->prepare('SELECT image_path FROM poll_options WHERE post_id = ? ORDER BY position');
    $keepStmt->execute([$optionPollId]);
    $keepImages = $keepStmt->fetchAll(PDO::FETCH_COLUMN);
    t_assert($editKeep['status'] === 302 && $keepImages[0] === $optionImagePath,
        'editing a poll keeps the option image that was kept');

    $editRemoveToken = t_csrf(t_request($baseUrl . '/edit_post.php?id=' . $optionPollId, [], $tmpCookie)['body']);
    $editRemove = t_request($baseUrl . '/edit_post.php?id=' . $optionPollId, [
        'post' => [
            'csrf_token' => $editRemoveToken,
            'post_id' => $optionPollId,
            'post_type' => 'poll',
            'title' => $optionPollQuestion,
            'poll_option' => ['With a picture', 'Plain text'],
            'poll_option_image_existing' => ['', ''],
        ],
    ], $tmpCookie);
    $removeStmt = $pdo->prepare('SELECT image_path FROM poll_options WHERE post_id = ? ORDER BY position');
    $removeStmt->execute([$optionPollId]);
    $removeImages = $removeStmt->fetchAll(PDO::FETCH_COLUMN);
    t_assert($editRemove['status'] === 302 && $removeImages[0] === null && $removeImages[1] === null,
        'removing the option image on edit clears it');

    $fakePollQuestion = '__regression_poll_fake_' . bin2hex(random_bytes(4));
    $fakePoll = t_request($baseUrl . '/create_post.php', [
        'post' => [
            'csrf_token' => $indexToken,
            'post_type' => 'poll',
            'title' => $fakePollQuestion,
            'poll_option' => ['Fake picture', 'Plain text'],
        ],
        'files' => ['poll_option_image[0]' => ['path' => $optionFake, 'type' => 'image/png', 'name' => 'option.png']],
    ], $tmpCookie);
    $fakePollStmt = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE user_id = ? AND title = ?');
    $fakePollStmt->execute([$tempUserId, $fakePollQuestion]);
    t_assert($fakePoll['status'] === 302 && (int)$fakePollStmt->fetchColumn() === 0,
        'a file that only claims to be an image is refused as a poll option image');

    $orphanPollQuestion = '__regression_poll_orphan_' . bin2hex(random_bytes(4));
    $orphanPoll = t_request($baseUrl . '/create_post.php', [
        'post' => [
            'csrf_token' => $indexToken,
            'post_type' => 'poll',
            'title' => $orphanPollQuestion,
            'poll_option' => ['', 'Plain text'],
        ],
        'files' => ['poll_option_image[0]' => ['path' => $optionPng, 'type' => 'image/png', 'name' => 'option.png']],
    ], $tmpCookie);
    $orphanPollStmt = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE user_id = ? AND title = ?');
    $orphanPollStmt->execute([$tempUserId, $orphanPollQuestion]);
    t_assert($orphanPoll['status'] === 302 && (int)$orphanPollStmt->fetchColumn() === 0,
        'a poll option image without option text is refused');

    @unlink($optionPng);
    @unlink($optionFake);

    // ----- Styled "font" letters are refused in every text field
    t_assert(has_styled_text('𝓓𝓪𝓺𝓾𝓲𝓵') && has_styled_text('𝐁𝐨𝐥𝐝') && has_styled_text('ⓒⓘⓡⓒⓛⓔ')
        && !has_styled_text('David Okoro') && !has_styled_text('名前テスト'),
        'only styled Unicode letters count as a fake font');

    $styledPost = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'discussion',
        'content' => 'Styled 𝓽𝓮𝔁𝓽 should not be saved.',
    ]], $tmpCookie);
    $styledPostStmt = $pdo->prepare("SELECT COUNT(*) FROM posts WHERE user_id = ? AND content LIKE '%should not be saved%'");
    $styledPostStmt->execute([$tempUserId]);
    t_assert($styledPost['status'] === 302 && (int)$styledPostStmt->fetchColumn() === 0,
        'a post written in a styled font is refused');

    $styledProfileError = '';
    try {
        save_profile_fields($pdo, ['id' => $tempUserId], ['name' => 'Load Tester', 'bio' => '𝓗𝓮𝓵𝓵𝓸']);
    } catch (RuntimeException $e) {
        $styledProfileError = $e->getMessage();
    }
    $styledBioStmt = $pdo->prepare('SELECT bio FROM users WHERE id = ?');
    $styledBioStmt->execute([$tempUserId]);
    t_assert($styledProfileError === STYLED_TEXT_MESSAGE && (string)$styledBioStmt->fetchColumn() !== '𝓗𝓮𝓵𝓵𝓸',
        'a profile bio in a styled font is refused');

    $styledName = '𝓓𝓪𝓺𝓾𝓲𝓵';
    $styledEmail = 'styled_' . bin2hex(random_bytes(4)) . '@example.com';
    // The register form's CSRF token belongs to the session that fetched the
    // page, so the GET and the POST share one cookie jar (a signed-in jar
    // would just redirect to the feed).
    $registerCookie = tempnam(sys_get_temp_dir(), 'koodbook-styled-register-');
    $registerToken = t_csrf(t_request($baseUrl . '/register.php', [], $registerCookie)['body']);
    // Signing up is limited to five attempts an hour per address, so each run
    // spends one. Start this check with a full allowance; the limiter itself
    // has its own tests.
    $pdo->prepare("DELETE FROM rate_limits WHERE action = 'register'")->execute();
    $styledRegister = t_request($baseUrl . '/register.php', ['post' => [
        'csrf_token' => $registerToken,
        'name' => $styledName,
        'email' => $styledEmail,
        'password' => 'Regression123!',
    ]], $registerCookie);
    @unlink($registerCookie);
    $styledUserStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
    $styledUserStmt->execute([$styledEmail]);
    t_assert((int)$styledUserStmt->fetchColumn() === 0 && str_contains($styledRegister['body'], 'Display name may only contain'),
        'a signup name in a styled font is refused');

    $pdo->prepare('UPDATE posts SET poll_ends_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $pollId]);
    $closedVote = t_request($baseUrl . '/poll_vote.php', ['post' => [
        'csrf_token' => $pollToken,
        'post_id' => $pollId,
        'option_id' => (int)$pollOptions[2]['id'],
        'return_to' => 'post.php?id=' . $pollId,
    ]], $tmpCookie);
    $storedVoteStmt->execute([$pollId, $tempUserId]);
    $closedVotes = $storedVoteStmt->fetchAll();
    $closedPage = t_request($baseUrl . '/post.php?id=' . $pollId, [], $tmpCookie);
    t_assert($closedVote['status'] === 302 && count($closedVotes) === 1
        && (int)$closedVotes[0]['option_id'] === (int)$pollOptions[1]['id']
        && str_contains($closedPage['body'], 'Poll closed'),
        'a closed poll keeps the last vote and takes no new ones');

    // ----- GIF picker: GIPHY URLs only, attached to posts and comments ----
    t_assert(giphy_url('https://media.giphy.com/media/abc123/giphy.gif') === 'https://media.giphy.com/media/abc123/giphy.gif'
        && giphy_url('https://media0.giphy.com/media/abc123/giphy.webp') !== null
        && giphy_url('https://evil.example/tracker.gif') === null
        && giphy_url('http://media.giphy.com/media/abc123/giphy.gif') === null
        && giphy_url('https://media.giphy.com/media/abc123/photo.jpg') === null,
        'only https GIPHY gif, webp and mp4 media are accepted');

    $gifSearch = t_request($baseUrl . '/gif_search.php?q=cats');
    $gifSearchData = t_json($gifSearch);
    t_assert(in_array($gifSearch['status'], [401, 503], true) && ($gifSearchData['ok'] ?? true) === false,
        'GIF search answers JSON and refuses anonymous or unconfigured requests');

    $gifPostTitle = '__regression_gif_' . bin2hex(random_bytes(4));
    $postGif = 'https://media.giphy.com/media/' . bin2hex(random_bytes(6)) . '/giphy.gif';
    $gifPostCreate = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'discussion',
        'title' => $gifPostTitle,
        'content' => 'This post carries a GIF from the picker.',
        'gif_url' => $postGif,
    ]], $tmpCookie);
    $gifPostStmt = $pdo->prepare('SELECT id FROM posts WHERE user_id = ? AND title = ?');
    $gifPostStmt->execute([$tempUserId, $gifPostTitle]);
    $gifPostId = (int)$gifPostStmt->fetchColumn();
    $gifRowStmt = $pdo->prepare('SELECT image_path FROM post_images WHERE post_id = ?');
    $gifRowStmt->execute([$gifPostId]);
    $storedPostGif = (string)$gifRowStmt->fetchColumn();
    $gifPostPage = t_request($baseUrl . '/post.php?id=' . $gifPostId, [], $tmpCookie);
    t_assert($gifPostCreate['status'] === 302 && $gifPostId > 0 && $storedPostGif === $postGif
        && str_contains($gifPostPage['body'], 'src="' . $postGif . '"'),
        'a GIF chosen in the composer is stored with the post and rendered from GIPHY');

    $badGifTitle = '__regression_gif_bad_' . bin2hex(random_bytes(4));
    $badGifPost = t_request($baseUrl . '/create_post.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_type' => 'discussion',
        'title' => $badGifTitle,
        'content' => 'This one tries to attach a foreign image.',
        'gif_url' => 'https://evil.example/tracker.gif',
    ]], $tmpCookie);
    $badGifStmt = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE user_id = ? AND title = ?');
    $badGifStmt->execute([$tempUserId, $badGifTitle]);
    t_assert($badGifPost['status'] === 302 && (int)$badGifStmt->fetchColumn() === 0,
        'a linked image outside GIPHY is refused');

    $gifPage = t_request($baseUrl . '/post.php?id=' . $gifPostId, [], $tmpCookie);
    $gifToken = t_csrf($gifPage['body']);
    $commentGif = 'https://media.giphy.com/media/' . bin2hex(random_bytes(6)) . '/giphy.gif';
    $gifComment = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => $gifToken,
        'post_id' => $gifPostId,
        'comment' => 'GIF below this line.',
        'gif_url' => $commentGif,
        'return_page' => 1,
    ]], $tmpCookie);
    $commentGifPage = t_request($baseUrl . '/post.php?id=' . $gifPostId, [], $tmpCookie);
    t_assert($gifComment['status'] === 302
        && str_contains($commentGifPage['body'], 'class="comment-gif"')
        && str_contains($commentGifPage['body'], 'GIF below this line.')
        && substr_count($commentGifPage['body'], $commentGif) === 1,
        'a comment GIF renders as media and hides its URL');

    $gifOnlyUrl = 'https://media.giphy.com/media/' . bin2hex(random_bytes(6)) . '/giphy.gif';
    $gifOnlyComment = t_request($baseUrl . '/add_comment.php', [
        'post' => [
            'csrf_token' => $gifToken,
            'post_id' => $gifPostId,
            'comment' => '',
            'gif_url' => $gifOnlyUrl,
            'return_page' => 1,
        ],
        'headers' => ['Accept: application/json'],
    ], $tmpCookie);
    $gifOnlyData = t_json($gifOnlyComment);
    t_assert($gifOnlyComment['status'] === 200 && ($gifOnlyData['ok'] ?? false) === true
        && str_contains((string)($gifOnlyData['html'] ?? ''), 'class="comment-gif"'),
        'a comment can be just a GIF');

    $noTextNoGif = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => $gifToken,
        'post_id' => $gifPostId,
        'comment' => '   ',
    ]], $tmpCookie);
    t_assert($noTextNoGif['status'] === 302, 'an empty comment without a GIF is still rejected');

    // ----- Hardening: headers, dot paths, CLI tools, return_to --------------
    $headerProbe = t_request($baseUrl . '/index.php');
    t_assert(str_contains($headerProbe['headers'], "script-src 'self';")
        && preg_match("/script-src[^;]*'unsafe-inline'/", $headerProbe['headers']) !== 1,
        'pages send a CSP that allows no inline scripts');
    t_assert(str_contains($headerProbe['headers'], 'X-Frame-Options: DENY'), 'pages refuse to be framed');
    t_assert(t_request($baseUrl . '/.git/config')['status'] === 403, 'dot folders such as .git are blocked');
    t_assert(in_array(t_request($baseUrl . '/.env')['status'], [403, 404], true), 'environment files are never served');
    $migrateProbe = t_request($baseUrl . '/migrate.php');
    t_assert($migrateProbe['status'] === 403 && stripos($migrateProbe['body'], 'command line') !== false,
        'migrations are refused over HTTP');
    $hashInfo = password_get_info(hash_password('probe'));
    t_assert(($hashInfo['options']['cost'] ?? 0) >= 12, 'new passwords use the hardened bcrypt cost');
    t_assert(safe_return_path('https://evil.example/x') === 'index.php'
        && safe_return_path('//evil.example') === 'index.php'
        && safe_return_path('/\\evil.example') === 'index.php'
        && safe_return_path("post.php?id=3\n") === 'post.php?id=3'
        && safe_return_path('post.php?id=3#comment-1') === 'post.php?id=3#comment-1',
        'return_to keeps local page paths and rejects external ones');
    $offsiteLike = t_request($baseUrl . '/toggle_like.php', ['post' => [
        'csrf_token' => $indexToken,
        'post_id' => $createdPostId,
        'return_to' => 'https://evil.example/steal',
    ]], $tmpCookie);
    t_assert($offsiteLike['status'] === 302 && stripos($offsiteLike['headers'], 'evil.example') === false,
        'a forged return_to cannot redirect off this site');

    // ----- Entered tag names are capitalised -------------------------------
    // The same helper backs ask.php, create_post/snippet/project and edit_post.
    $capTag = 'yycapital' . bin2hex(random_bytes(3));
    $capTagSlug = $capTag;
    sync_post_tags($pdo, $createdPostId, '  ' . $capTag . ' ,  ' . strtoupper($capTag) . ', ' . $capTag . ' topic');
    $capStmt = $pdo->prepare('SELECT t.name FROM tags t JOIN post_tags pt ON pt.tag_id = t.id WHERE pt.post_id = ? ORDER BY t.name');
    $capStmt->execute([$createdPostId]);
    $capNames = array_map('strval', $capStmt->fetchAll(PDO::FETCH_COLUMN));
    t_assert(in_array(ucfirst($capTag), $capNames, true), 'a lower-case tag is stored with its first letter capitalised');
    t_assert(in_array(ucfirst($capTag) . ' topic', $capNames, true), 'only the first letter of a multi-word tag changes');
    t_assert(count($capNames) === 2, 'the same tag typed in different case stays a single tag');

    // ----- Personal post pins --------------------------------------------
    // An author's pin is private to their own feed, replaces their previous
    // pin, and never sets the global admin pin.
    $secondInsert = $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content) VALUES (?, 'discussion', ?, 'Second post for the pin check.')");
    $secondInsert->execute([$tempUserId, '__regression_pin_' . bin2hex(random_bytes(4))]);
    $secondPostId = (int)$pdo->lastInsertId();
    $pinAction = function (int $postId) use ($baseUrl, $tmpCookie, $indexToken): array {
        return t_request($baseUrl . '/toggle_pin.php', ['post' => [
            'csrf_token' => $indexToken,
            'type' => 'post',
            'id' => $postId,
            'return_to' => 'index.php',
        ]], $tmpCookie);
    };
    t_assert($pinAction($createdPostId)['status'] === 302, 'a post author can pin their own post');
    $pinStmt = $pdo->prepare('SELECT post_id FROM user_pinned_posts WHERE user_id = ?');
    $pinStmt->execute([$tempUserId]);
    t_assert((int)$pinStmt->fetchColumn() === $createdPostId, 'the author pin is stored for that account only');
    $globalPinStmt = $pdo->prepare('SELECT is_pinned FROM posts WHERE id = ?');
    $globalPinStmt->execute([$createdPostId]);
    t_assert((int)$globalPinStmt->fetchColumn() === 0, 'an author pin does not pin the post for everyone');
    $authorFeed = t_request($baseUrl . '/index.php', [], $tmpCookie);
    $pinnedPos = strpos($authorFeed['body'], 'post.php?id=' . $createdPostId);
    $newerPos = strpos($authorFeed['body'], 'post.php?id=' . $secondPostId);
    t_assert($pinnedPos !== false && $newerPos !== false && $pinnedPos < $newerPos, 'the pinned post leads the author feed');
    t_assert(str_contains($authorFeed['body'], 'Unpin') && str_contains($authorFeed['body'], 'card-menu-item'), 'the pin control lives in the card options menu');
    $ownCardStart = strpos($authorFeed['body'], 'id="post-' . $createdPostId . '"');
    $ownCardEnd = $ownCardStart === false ? false : strpos($authorFeed['body'], '</article>', $ownCardStart);
    $ownCard = ($ownCardStart !== false && $ownCardEnd !== false) ? substr($authorFeed['body'], $ownCardStart, $ownCardEnd - $ownCardStart) : '';
    t_assert($ownCard !== '' && str_contains($ownCard, 'Pinned by you') && str_contains($ownCard, 'pin-badge-personal'), 'the pinned post shows a personal Pinned badge on its feed card');
    $profilePinPage = t_request($baseUrl . '/profile.php?id=' . $tempUserId, [], $tmpCookie);
    t_assert($profilePinPage['status'] === 200 && str_contains($profilePinPage['body'], 'Pinned by you'), 'the pinned post shows the same badge in the profile post list');
    t_assert($pinAction($secondPostId)['status'] === 302, 'pinning another post succeeds');
    $pinCountStmt = $pdo->prepare('SELECT COUNT(*) FROM user_pinned_posts WHERE user_id = ?');
    $pinCountStmt->execute([$tempUserId]);
    $pinStmt->execute([$tempUserId]);
    t_assert((int)$pinCountStmt->fetchColumn() === 1 && (int)$pinStmt->fetchColumn() === $secondPostId, 'each account keeps exactly one pin, and the newest replaces it');
    $pinAction($secondPostId);
    $pinCountStmt->execute([$tempUserId]);
    t_assert((int)$pinCountStmt->fetchColumn() === 0, 'pinning the same post again removes the pin');

    $likeToken = t_csrf($indexPage['body']);
    $like = t_request($baseUrl . '/toggle_like.php', ['post' => [
        'csrf_token' => $likeToken,
        'post_id' => $postId,
        'return_to' => 'post.php?id=' . $postId,
    ]], $tmpCookie);
    t_assert($like['status'] === 302, 'authenticated user can like a post');
    $likeStmt = $pdo->prepare('SELECT COUNT(*) FROM likes WHERE post_id = ? AND user_id = ?');
    $likeStmt->execute([$postId, $tempUserId]);
    t_assert((int)$likeStmt->fetchColumn() === 1, 'like is stored');

    // ----- Bookmark cards keep the viewer's like/save state -----------------
    $pdo->prepare('INSERT IGNORE INTO post_bookmarks (user_id, post_id) VALUES (?, ?)')->execute([$tempUserId, $postId]);
    $bookmarksPage = t_request($baseUrl . '/bookmarks.php', [], $tmpCookie);
    t_assert($bookmarksPage['status'] === 200 && str_contains($bookmarksPage['body'], 'is-bookmarked') && str_contains($bookmarksPage['body'], 'is-liked') && str_contains($bookmarksPage['body'], 'Saved'), 'bookmark cards show the viewer saved and liked state');
    t_assert(preg_match('/class="back-link" href="[^"]*\/index\.php"/', $bookmarksPage['body']) === 1
        && str_contains($bookmarksPage['body'], '<span>Feed</span>')
        && str_contains($bookmarksPage['body'], 'bookmarks.php?type=question') && str_contains($bookmarksPage['body'], 'aria-label="Filter bookmarks"'),
        'bookmarks link back to the feed and offer type filters');
    $bookmarkQuestions = t_request($baseUrl . '/bookmarks.php?type=question', [], $tmpCookie);
    t_assert($bookmarkQuestions['status'] === 200 && !str_contains($bookmarkQuestions['body'], 'post.php?id=' . $postId),
        'a bookmark filter hides saved posts of other types');

    $postPage = t_request($baseUrl . '/post.php?id=' . $postId, [], $tmpCookie);
    $commentToken = t_csrf($postPage['body']);
    t_assert(str_contains($postPage['body'], 'card-menu-item') && str_contains($postPage['body'], 'report.php?type=post') && !str_contains($postPage['body'], 'action-report'), 'report lives in the card options menu, not the action row');

    // ----- Detail pages link back home and show their category ------------
    $crumbCategory = $pdo->query('SELECT id, category_name FROM categories ORDER BY id LIMIT 1')->fetch();
    if ($crumbCategory) {
        $pdo->prepare('UPDATE posts SET category_id = ? WHERE id = ?')->execute([(int)$crumbCategory['id'], $postId]);
    }
    $crumbPage = t_request($baseUrl . '/post.php?id=' . $postId, [], $tmpCookie);
    t_assert(str_contains($crumbPage['body'], 'class="breadcrumb"') && str_contains($crumbPage['body'], 'aria-label="Breadcrumb"'), 'post page renders a breadcrumb trail');
    if ($crumbCategory) {
        t_assert(str_contains($crumbPage['body'], 'index.php?category=' . (int)$crumbCategory['id']) && str_contains($crumbPage['body'], '>' . e($crumbCategory['category_name']) . '<'), 'breadcrumb links to the post category by name');
    }
    $addComment = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => $commentToken,
        'post_id' => $postId,
        'comment' => 'Regression comment from the temporary user.',
        'return_page' => 1,
    ]], $tmpCookie);
    t_assert($addComment['status'] === 302, 'authenticated user can submit a comment');
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ? AND user_id = ?');
    $countStmt->execute([$postId, $tempUserId]);
    t_assert((int)$countStmt->fetchColumn() === 1, 'submitted comment is stored');

    // Fetch posts get the rendered row back instead of a redirect, so the
    // thread updates in place.
    $instantComment = t_request($baseUrl . '/add_comment.php', [
        'post' => [
            'csrf_token' => $commentToken,
            'post_id' => $postId,
            'comment' => 'Instant comment that skips the reload.',
            'return_page' => 1,
        ],
        'headers' => ['Accept: application/json'],
    ], $tmpCookie);
    $instantData = t_json($instantComment);
    $instantHtml = (string)($instantData['html'] ?? '');
    t_assert($instantComment['status'] === 200
        && ($instantData['ok'] ?? false) === true
        && ($instantData['is_reply'] ?? true) === false
        && ($instantData['position'] ?? '') === 'first'
        && str_contains($instantHtml, 'Instant comment that skips the reload.')
        && str_contains($instantHtml, 'id="comment-' . (int)($instantData['comment_id'] ?? 0) . '"')
        && str_contains($instantHtml, 'reply-form-' . (int)($instantData['comment_id'] ?? 0)),
        'a comment posted with fetch returns the rendered thread instead of a redirect');
    $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([(int)($instantData['comment_id'] ?? 0)]);

    $instantReply = t_request($baseUrl . '/add_comment.php', [
        'post' => [
            'csrf_token' => $commentToken,
            'post_id' => $postId,
            'parent_comment_id' => $rootId,
            'comment' => 'Instant reply that skips the reload.',
            'return_page' => 1,
        ],
        'headers' => ['Accept: application/json'],
    ], $tmpCookie);
    $instantReplyData = t_json($instantReply);
    $instantReplyHtml = (string)($instantReplyData['html'] ?? '');
    t_assert($instantReply['status'] === 200
        && ($instantReplyData['is_reply'] ?? false) === true
        && str_contains($instantReplyHtml, 'comment-row reply-row')
        && str_contains($instantReplyHtml, 'Instant reply that skips the reload.')
        && str_contains($instantReplyHtml, 'data-reply-target="reply-form-' . $rootId . '"'),
        'a reply posted with fetch returns just the reply row for its thread');
    $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([(int)($instantReplyData['comment_id'] ?? 0)]);

    $instantRejected = t_request($baseUrl . '/add_comment.php', [
        'post' => [
            'csrf_token' => $commentToken,
            'post_id' => $postId,
            'comment' => '   ',
        ],
        'headers' => ['Accept: application/json'],
    ], $tmpCookie);
    t_assert($instantRejected['status'] === 400 && ($instantRejected['body'][0] ?? '') === '{',
        'an instant comment failure reports JSON the page can show in place');

    // ----- Deleting a comment from its options menu ---------------------
    $commentPage = t_request($baseUrl . '/post.php?id=' . $postId, [], $tmpCookie);
    $ownCommentStmt = $pdo->prepare('SELECT id FROM comments WHERE post_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1');
    $ownCommentStmt->execute([$postId, $tempUserId]);
    $ownCommentId = (int)$ownCommentStmt->fetchColumn();
    t_assert($ownCommentId > 0 && str_contains($commentPage['body'], 'delete_comment.php')
        && str_contains($commentPage['body'], 'name="comment_id" value="' . $ownCommentId . '"'),
        'own comments offer delete in the options menu');

    // Sorting stays part of every comment action URL, not just the toolbar.
    ob_start();
    comment_actions_menu(['id' => $ownCommentId, 'user_id' => $tempUserId, 'is_pinned' => 0],
        ['id' => $postId, 'user_id' => 1], ['id' => $tempUserId, 'role' => 'user'], 1, 'post.php', true, 'all');
    $sortedActionMenu = (string)ob_get_clean();
    t_assert(str_contains($sortedActionMenu, 'edit_comment.php?id=' . $ownCommentId)
        && str_contains($sortedActionMenu, 'comments=all')
        && str_contains($sortedActionMenu, 'name="comment_sort" value="all"'),
        'comment actions carry the selected sort');
    ob_start();
    comment_actions_menu(['id' => $ownCommentId, 'user_id' => $tempUserId, 'is_pinned' => 0],
        ['id' => $postId, 'user_id' => 1], ['id' => 1, 'role' => 'admin'], 1, 'post.php', true, 'all');
    $sortedPinMenu = (string)ob_get_clean();
    t_assert(str_contains($sortedPinMenu, 'name="return_to"') && str_contains($sortedPinMenu, 'comments=all'),
        'pinning a comment returns to the selected sort');

    $editPage = t_request($baseUrl . '/edit_comment.php?id=' . $ownCommentId . '&context=post&page=1&comments=all', [], $tmpCookie);
    t_assert($editPage['status'] === 200 && str_contains($editPage['body'], 'comments=all')
        && str_contains($editPage['body'], 'name="comment_sort" value="all"'),
        'the comment editor keeps the selected sort');
    $editComment = t_request($baseUrl . '/edit_comment.php?id=' . $ownCommentId . '&context=post&page=1&comments=all', ['post' => [
        'csrf_token' => t_csrf($editPage['body']),
        'comment_id' => $ownCommentId,
        'context' => 'post',
        'page' => 1,
        'comment_sort' => 'all',
        'comment' => 'Edited with the All sort selected.',
    ]], $tmpCookie);
    t_assert($editComment['status'] === 302 && str_contains($editComment['headers'], 'comments=all'),
        'saving an edit returns to the selected sort');

    $pdo->prepare('INSERT INTO comments (post_id, user_id, parent_comment_id, comment) VALUES (?, ?, ?, ?)')
        ->execute([$postId, $tempUserId, $ownCommentId, 'Reply that goes with its parent comment.']);
    $cascadeReplyId = (int)$pdo->lastInsertId();
    $deleteComment = t_request($baseUrl . '/delete_comment.php', ['post' => [
        'csrf_token' => t_csrf($commentPage['body']),
        'comment_id' => $ownCommentId,
        'context' => 'post',
        'page' => 1,
        'comment_sort' => 'all',
    ]], $tmpCookie);
    $goneStmt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE id IN (?, ?)');
    $goneStmt->execute([$ownCommentId, $cascadeReplyId]);
    t_assert($deleteComment['status'] === 302 && str_contains($deleteComment['headers'], 'comments=all')
        && (int)$goneStmt->fetchColumn() === 0, 'deleting a comment removes it and returns to the selected sort');

    // ----- Replying to a reply (YouTube-style flat thread) ---------------
    $threadPage = t_request($baseUrl . '/post.php?id=' . $postId . '&page=2&all_replies=' . $rootId, [], $tmpCookie);
    t_assert(str_contains($threadPage['body'], 'data-reply-target="reply-form-' . $rootId . '"'),
        'replies offer a reply button that answers through the thread form');
    $replyAuthorName = (string)$pdo->query('SELECT name FROM users WHERE id = 1')->fetchColumn();
    $replyToReply = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => t_csrf($threadPage['body']),
        'post_id' => $postId,
        'parent_comment_id' => $lastReplyId,
        'comment' => 'Answering a reply.',
        'return_page' => 2,
    ]], $tmpCookie);
    $nestedStmt = $pdo->prepare('SELECT parent_comment_id, comment FROM comments WHERE post_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1');
    $nestedStmt->execute([$postId, $tempUserId]);
    $nestedReply = $nestedStmt->fetch() ?: [];
    t_assert($replyToReply['status'] === 302
        && (int)($nestedReply['parent_comment_id'] ?? 0) === $rootId
        && str_starts_with((string)($nestedReply['comment'] ?? ''), '@' . $replyAuthorName . ' '),
        'replying to a reply joins the same thread with an @mention');
    $replyAuthorId = (int)$pdo->query('SELECT user_id FROM comments WHERE id = ' . (int)$lastReplyId)->fetchColumn();
    $formReply = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => t_csrf($threadPage['body']),
        'post_id' => $postId,
        'parent_comment_id' => $rootId,
        'reply_to_comment' => $lastReplyId,
        'comment' => 'Answering through the thread form.',
        'return_page' => 2,
    ]], $tmpCookie);
    $replyNotifyStmt = $pdo->prepare("SELECT recipient_id FROM notifications WHERE post_id = ? AND actor_id = ? AND type = 'reply' ORDER BY id DESC LIMIT 1");
    $replyNotifyStmt->execute([$postId, $tempUserId]);
    t_assert($formReply['status'] === 302 && (int)$replyNotifyStmt->fetchColumn() === $replyAuthorId,
        'a reply inside the thread notifies the person being answered');

    // Hitting the comment rate limit must not drop the selected sort either.
    $commentBucket = hash('sha256', 'user:' . $tempUserId);
    $rateInsert = $pdo->prepare("INSERT INTO rate_limits (bucket, action) VALUES (?, 'comment')");
    for ($i = 0; $i < 30; $i++) $rateInsert->execute([$commentBucket]);
    $limitedComment = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => t_csrf($threadPage['body']),
        'post_id' => $postId,
        'comment' => 'This attempt should be rate limited.',
        'return_page' => 2,
        'comment_sort' => 'all',
    ]], $tmpCookie);
    t_assert($limitedComment['status'] === 302 && str_contains($limitedComment['headers'], 'page=2')
        && str_contains($limitedComment['headers'], 'comments=all'),
        'the comment rate-limit redirect keeps the selected sort');
    $pdo->prepare("DELETE FROM rate_limits WHERE bucket = ? AND action = 'comment'")->execute([$commentBucket]);

    // ----- Comment likes and emoji reactions ----------------------------
    t_assert(str_contains($authorMenuHtml, 'data-comment-like="' . $rootId . '"')
        && str_contains($authorMenuHtml, 'comment-react-palette'),
        'comments and replies offer a like control and an emoji palette');
    $threadToken = t_csrf($threadPage['body']);
    $likeComment = t_request($baseUrl . '/comment_reaction.php', ['post' => [
        'csrf_token' => $threadToken,
        'action' => 'like',
        'comment_id' => $rootId,
    ]], $tmpCookie);
    $likeState = json_decode((string)$likeComment['body'], true) ?: [];
    t_assert($likeComment['status'] === 200 && ($likeState['likes'] ?? 0) === 1 && !empty($likeState['liked']),
        'a comment can be liked and the new count comes back');
    $unlikeComment = t_request($baseUrl . '/comment_reaction.php', ['post' => [
        'csrf_token' => $threadToken,
        'action' => 'like',
        'comment_id' => $rootId,
    ]], $tmpCookie);
    $unlikeState = json_decode((string)$unlikeComment['body'], true) ?: [];
    t_assert(($unlikeState['likes'] ?? -1) === 0 && empty($unlikeState['liked']),
        'liking the same comment again removes the like');
    $reactComment = t_request($baseUrl . '/comment_reaction.php', ['post' => [
        'csrf_token' => $threadToken,
        'action' => 'emoji',
        'comment_id' => $rootId,
        'emoji' => '👍',
    ]], $tmpCookie);
    $reactState = json_decode((string)$reactComment['body'], true) ?: [];
    $firstChip = $reactState['reactions'][0] ?? [];
    t_assert($reactComment['status'] === 200 && ($firstChip['emoji'] ?? '') === '👍'
        && (int)($firstChip['count'] ?? 0) === 1 && !empty($firstChip['mine']),
        'an emoji reaction is stored and marked as the viewer own');
    $pdo->prepare('INSERT INTO comment_reactions (comment_id, user_id, emoji) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)')
        ->execute([$rootId, $otherUserId, '😂']);
    $multiState = comment_reactions_for($pdo, [$rootId], $tempUserId)[$rootId]['reactions'] ?? [];
    $multiEmoji = array_column($multiState, 'emoji');
    t_assert(in_array('👍', $multiEmoji, true) && in_array('😂', $multiEmoji, true) && count($multiState) === 2,
        'different people using different emoji keep separate chips and counts');
    $pdo->prepare('DELETE FROM comment_reactions WHERE comment_id = ? AND user_id = ?')->execute([$rootId, $otherUserId]);
    $reactedPage = t_request($baseUrl . '/post.php?id=' . $postId . '&page=2&all_replies=' . $rootId, [], $tmpCookie);
    t_assert(str_contains($reactedPage['body'], 'data-comment-emoji="👍"') && str_contains($reactedPage['body'], 'comment-like'),
        'the comment renders its like control and reaction chips');

    // ----- Followers and following lists ---------------------------------
    $otherUser = $pdo->query('SELECT id, name FROM users WHERE id <> ' . (int)$tempUserId . " ORDER BY id LIMIT 1")->fetch();
    if ($otherUser) {
        $pdo->prepare('INSERT IGNORE INTO follows (follower_id, followed_id) VALUES (?, ?)')->execute([(int)$otherUser['id'], (int)$tempUserId]);
        $followersPage = t_request($baseUrl . '/followers.php?id=' . (int)$tempUserId, [], $tmpCookie);
        t_assert($followersPage['status'] === 200 && str_contains($followersPage['body'], e($otherUser['name'])) && str_contains($followersPage['body'], 'Followers (1)'), 'followers list shows who follows the profile');
        $followingPage = t_request($baseUrl . '/followers.php?id=' . (int)$otherUser['id'] . '&view=following', [], $tmpCookie);
        t_assert($followingPage['status'] === 200 && str_contains($followingPage['body'], 'Following (1)') && str_contains($followingPage['body'], 'followers.php?id=' . (int)$otherUser['id'] . '&amp;view=following'), 'following list shows the accounts a user follows');
        $profileStats = t_request($baseUrl . '/profile.php?id=' . (int)$tempUserId, [], $tmpCookie);
        t_assert(str_contains($profileStats['body'], 'followers.php?id=' . (int)$tempUserId) && str_contains($profileStats['body'], 'view=following'), 'profile stats link to the follower lists');
    }

    // ----- Security, drafts, SEO and media helpers ------------------------
    t_assert(str_contains($indexPage['body'], 'data-draft-key="composer-new"'), 'composer exposes draft autosave hooks');
    t_assert(str_contains($postPage['body'], 'data-compose-open') && str_contains($postPage['body'], 'id="composer-modal"')
        && str_contains($postPage['body'], 'data-draft-key="composer-new"'),
        'pages without the inline composer offer a new-post button and dialog');
    t_assert(!str_contains($indexPage['body'], 'data-compose-open') && !str_contains($indexPage['body'], 'id="composer-modal"'),
        'the feed keeps one inline composer without a duplicate dialog');
    t_assert(str_contains($indexPage['body'], 'class="mobile-search"'),
        'the mobile drawer carries a search form');
    t_assert(str_contains($postPage['body'], 'aria-label="Post content"') && str_contains($postPage['body'], 'aria-label="Post title (optional)"'),
        'the composer fields keep accessible names');
    t_assert(str_contains($indexPage['body'], 'class="top-search-submit"'), 'the header search bar has a submit button');
    t_assert(!str_contains($indexPage['body'], '>Edit profile<'), 'the account menu no longer offers Edit profile');
    t_assert(strpos($postPage['body'], 'comment-interactions') < strpos($postPage['body'], 'comment-reply-toggle'),
        'the Reply control follows the comment interactions so it can sit at the right edge');
    foreach (['search.php?q=regression', 'settings.php', 'notifications.php', 'create_project.php'] as $backPage) {
        $backResponse = t_request($baseUrl . '/' . $backPage, [], $tmpCookie);
        t_assert($backResponse['status'] === 200 && str_contains($backResponse['body'], 'class="back-link"')
            && str_contains($backResponse['body'], '<span>Feed</span>'),
            $backPage . ' links back to the feed');
    }
    $questionsPage = t_request($baseUrl . '/questions.php');
    t_assert($questionsPage['status'] === 200 && str_contains($questionsPage['body'], '<span>Feed</span>'),
        'the questions sidebar links to the feed');
    t_assert(substr_count($indexPage['body'], 'class="composer-limit"') === 7 && str_contains($indexPage['body'], 'data-limit-for="content"')
        && str_contains($indexPage['body'], 'data-limit-for="title"') && str_contains($indexPage['body'], 'data-limit-for="tags"'),
        'the composer puts a character limit under every limited field');
    t_assert(str_contains($indexPage['body'], 'class="file-label upload-add"><svg class="icon"'),
        'the add images label uses the image icon');

    t_assert(preg_match('/<button class="action-button[^"]*" type="submit"><svg class="icon"/', $postPage['body']) === 1 && !str_contains($postPage['body'], '♡ Like'), 'post action buttons use icons instead of text glyphs');
    t_assert(str_contains($postPage['body'], 'rel="canonical" href="' . $baseUrl . '/post.php?id=' . $postId . '"'), 'post page emits a canonical URL');
    t_assert(str_contains($postPage['body'], 'property="og:title"'), 'post page emits Open Graph metadata');
    $sitemap = t_request($baseUrl . '/sitemap.php');
    t_assert($sitemap['status'] === 200 && str_contains($sitemap['body'], '<urlset') && str_contains($sitemap['body'], 'post.php?id=' . $createdPostId), 'sitemap lists public posts');
    $seoTitle = '__regression_question_' . bin2hex(random_bytes(4));
    $seoStmt = $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content, visibility) VALUES (?, 'question', ?, 'Structured data test question.', 'public')");
    $seoStmt->execute([$tempUserId, $seoTitle]);
    $seoQuestionId = (int)$pdo->lastInsertId();
    $seoQuestion = t_request($baseUrl . '/question.php?id=' . $seoQuestionId);
    t_assert($seoQuestion['status'] === 200 && str_contains($seoQuestion['body'], '"@type":"QAPage"'), 'question pages emit QAPage JSON-LD');
    t_assert(str_contains($seoQuestion['body'], 'class="breadcrumb"') && str_contains($seoQuestion['body'], '>Questions</a>'), 'question page links back to the questions listing');
    $pdo->prepare("INSERT INTO answers (question_post_id, user_id, body) VALUES (?, ?, 'Upvote icon check answer.')")->execute([$seoQuestionId, $tempUserId]);
    $votePage = t_request($baseUrl . '/question.php?id=' . $seoQuestionId, [], $tmpCookie);
    t_assert(str_contains($votePage['body'], 'M12 4 5 12h4v8h6v-8h4z') && str_contains($votePage['body'], 'Helpful') && !str_contains($votePage['body'], '▲ Helpful'), 'answer vote buttons use the upvote icon instead of a text glyph');

    $onboarding = t_request($baseUrl . '/onboarding.php', [], $tmpCookie);
    t_assert($onboarding['status'] === 200 && str_contains($onboarding['body'], 'Your first steps'), 'onboarding checklist renders for a new user');

    $limitScope = 'regression-limit-' . bin2hex(random_bytes(4));
    t_assert(rate_limit_attempt($pdo, 'regression_limit', 2, 60, $limitScope), 'rate limiter allows the first attempt');
    t_assert(rate_limit_attempt($pdo, 'regression_limit', 2, 60, $limitScope), 'rate limiter allows the second attempt');
    t_assert(!rate_limit_attempt($pdo, 'regression_limit', 2, 60, $limitScope), 'rate limiter blocks attempts over the limit');
    $pdo->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute([hash('sha256', $limitScope)]);

    $loginScope = 'regression-login-' . bin2hex(random_bytes(4));
    t_assert(!rate_limit_exceeded($pdo, 'login', 1, 60, $loginScope), 'checking the login limit records nothing');
    rate_limit_record($pdo, 'login', $loginScope);
    t_assert(rate_limit_exceeded($pdo, 'login', 1, 60, $loginScope), 'a failed login counts toward the login limit');
    rate_limit_clear($pdo, 'login', $loginScope);
    t_assert(!rate_limit_exceeded($pdo, 'login', 1, 60, $loginScope), 'a successful login clears earlier failures');

    t_assert(issue_email_verification($pdo, $tempUserId), 'verification email is issued');
    $verifyToken = t_last_mail_token(mail_log_path(), 'verify_email.php');
    t_assert($verifyToken !== '' && verify_email_with_token($pdo, $verifyToken), 'verification token confirms the email');
    $verifiedStmt = $pdo->prepare('SELECT email_verified_at FROM users WHERE id = ?');
    $verifiedStmt->execute([$tempUserId]);
    t_assert((string)$verifiedStmt->fetchColumn() !== '', 'email verification timestamp is stored');

    t_assert(issue_password_reset($pdo, $tempEmail), 'password reset email is issued');
    $resetToken = t_last_mail_token(mail_log_path(), 'reset_password.php');
    t_assert($resetToken !== '' && reset_password_with_token($pdo, $resetToken, 'NewRegression123!'), 'password reset token changes the password');
    $newHashStmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
    $newHashStmt->execute([$tempUserId]);
    t_assert(password_verify('NewRegression123!', (string)$newHashStmt->fetchColumn()), 'new password verifies');

    $staleSession = t_request($baseUrl . '/notifications_unread.php', [], $tmpCookie);
    t_assert($staleSession['status'] === 401, 'password reset revokes the existing session');
    $reloginPage = t_request($baseUrl . '/login.php', [], $tmpCookie);
    $relogin = t_request($baseUrl . '/login.php', ['post' => [
        'csrf_token' => t_csrf($reloginPage['body']),
        'email' => $tempEmail,
        'password' => 'NewRegression123!',
    ]], $tmpCookie);
    t_assert($relogin['status'] === 302, 'user can log in again after a password reset');

    $smtpMessage = smtp_build_message('dev@example.com', 'Confirm your email', "Hi there,\r\nLine two");
    [$smtpHeaders, $smtpBody] = explode("\r\n\r\n", $smtpMessage, 2) + [1 => ''];
    t_assert(str_contains($smtpHeaders, 'To: <dev@example.com>') && str_contains($smtpHeaders, 'Content-Transfer-Encoding: base64'), 'SMTP message builder sets recipient and encoding');
    t_assert(base64_decode($smtpBody) === "Hi there,\r\nLine two", 'SMTP message body round-trips through base64');

    // ----- Email delivery: suppression, retry queue, one-click headers ------
    $smtpOneClick = smtp_build_message('dev@example.com', 'Activity', 'Body', [
        'List-Unsubscribe: <https://example.com/unsubscribe.php?u=1&k=likes&s=abc>',
        'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
    ]);
    t_assert(str_contains($smtpOneClick, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click'), 'activity mail carries RFC 8058 one-click headers');
    t_assert(!str_contains(explode("\r\n\r\n", $smtpOneClick)[1] ?? '', 'List-Unsubscribe'), 'extra headers stay above the body');

    $suppressedAddress = 'bounce-' . bin2hex(random_bytes(4)) . '@example.com';
    t_assert(send_app_mail($suppressedAddress, 'Suppression probe', 'Body'), 'mail is sent before an address is suppressed');
    suppress_email_address($pdo, $suppressedAddress, '550 mailbox unavailable');
    $mailBefore = (string)file_get_contents(mail_log_path());
    t_assert(email_address_suppressed($pdo, strtoupper($suppressedAddress)), 'a bounced address is recorded as suppressed');
    t_assert(!send_app_mail($suppressedAddress, 'Suppression probe 2', 'Body'), 'suppressed addresses are skipped');
    t_assert((string)file_get_contents(mail_log_path()) === $mailBefore, 'nothing is written for a suppressed address');

    $queueAddress = 'retry-' . bin2hex(random_bytes(4)) . '@example.com';
    email_queue_add($pdo, $queueAddress, 'Queued retry', 'Body text', ['List-Unsubscribe: <https://example.com/u>'], 'connection reset');
    $outbox = process_email_outbox($pdo);
    t_assert($outbox['sent'] >= 1 && str_contains((string)file_get_contents(mail_log_path()), 'Queued retry'), 'a queued message is retried and delivered');
    $leftoverStmt = $pdo->prepare('SELECT COUNT(*) FROM email_outbox WHERE address = ?');
    $leftoverStmt->execute([$queueAddress]);
    t_assert((int)$leftoverStmt->fetchColumn() === 0, 'a delivered retry leaves the queue');

    // absolute_url() is right for the site, but the CLI has no real base path;
    // keep the signed query and point it at the test URL.
    $oneClickQuery = preg_replace('#^.*?unsubscribe\.php\?#', '', unsubscribe_url($pdo, $tempUserId, 'likes'));
    $oneClick = t_request($baseUrl . '/unsubscribe.php?' . $oneClickQuery, ['post' => ['List-Unsubscribe' => 'One-Click']], $tmpCookie);
    $likesOptIn = $pdo->prepare('SELECT email_notify_likes FROM users WHERE id = ?');
    $likesOptIn->execute([$tempUserId]);
    t_assert($oneClick['status'] === 200 && (int)$likesOptIn->fetchColumn() === 0, 'a RFC 8058 POST turns the activity email off without a session');
    $digestHeaders = unsubscribe_mail_headers($pdo, $tempUserId, 'digest');
    t_assert(count($digestHeaders) === 2 && str_contains($digestHeaders[0], 'unsubscribe.php'), 'digest mail links a one-click unsubscribe for the digest bucket');
    $pdo->prepare('DELETE FROM email_suppressions WHERE address = ?')->execute([$suppressedAddress]);

    // ----- Moderation: automatic hiding after repeated reports --------------
    $autoHideInsert = $pdo->prepare('INSERT INTO posts (user_id, title, content, visibility) VALUES (?, ?, ?, ?)');
    $autoHideInsert->execute([$tempUserId, '__regression_autohide_' . bin2hex(random_bytes(4)), 'Reported fixture post.', 'public']);
    $autoHideId = (int)$pdo->lastInsertId();
    $reportInsert = $pdo->prepare('INSERT INTO reports (reporter_id, post_id, reason) VALUES (?, ?, ?)');
    foreach ([1, 2, $tempUserId] as $reporterId) $reportInsert->execute([$reporterId, $autoHideId, 'Regression report']);
    t_assert(distinct_open_reporters($pdo, 'post', $autoHideId) === 3, 'distinct reporters are counted once each');
    t_assert(maybe_auto_hide_post($pdo, $autoHideId), 'a report pile-up hides the post');
    $hiddenStmt = $pdo->prepare('SELECT visibility, auto_hidden_from, auto_hidden_at FROM posts WHERE id = ?');
    $hiddenStmt->execute([$autoHideId]);
    $hiddenRow = $hiddenStmt->fetch();
    t_assert($hiddenRow['visibility'] === 'private' && $hiddenRow['auto_hidden_from'] === 'public' && $hiddenRow['auto_hidden_at'] !== null, 'a hidden post keeps its previous visibility');
    t_assert(!maybe_auto_hide_post($pdo, $autoHideId), 'an already hidden post is not hidden twice');
    t_assert(restore_auto_hidden_post($pdo, $autoHideId), 'restoring an auto-hidden post works');
    $restoredHide = $pdo->prepare('SELECT visibility, auto_hidden_at FROM posts WHERE id = ?');
    $restoredHide->execute([$autoHideId]);
    $restoredRow = $restoredHide->fetch();
    t_assert($restoredRow['visibility'] === 'public' && $restoredRow['auto_hidden_at'] === null, 'the post returns to its original visibility');
    $pdo->prepare('DELETE FROM reports WHERE post_id = ?')->execute([$autoHideId]);
    $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$autoHideId]);

    // ----- Reputation and tag following -------------------------------------
    $repInsert = $pdo->prepare('INSERT INTO posts (user_id, title, content) VALUES (?, ?, ?)');
    $repInsert->execute([$tempUserId, '__regression_rep_' . bin2hex(random_bytes(4)), 'Reputation fixture.']);
    $repPostId = (int)$pdo->lastInsertId();
    $reputationBefore = user_reputation($pdo, $tempUserId);
    $likeStmt = $pdo->prepare('INSERT IGNORE INTO likes (post_id, user_id) VALUES (?, ?)');
    $likeStmt->execute([$repPostId, $otherUserId]);
    $reputation = user_reputation($pdo, $tempUserId);
    t_assert($reputation['post_likes'] === $reputationBefore['post_likes'] + 1
        && $reputation['score'] === $reputationBefore['score'] + REPUTATION_WEIGHTS['post_likes'], 'a like on a post earns reputation');
    t_assert(reputation_tier(0) === 'Newcomer' && reputation_tier(25) === 'Regular' && reputation_tier(200) === 'Veteran', 'reputation tiers follow the score');
    $pdo->prepare('DELETE FROM likes WHERE post_id = ?')->execute([$repPostId]);
    $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$repPostId]);

    $tagRow = $pdo->query('SELECT id FROM tags ORDER BY id LIMIT 1')->fetch();
    if ($tagRow) {
        $tagIdForFollow = (int)$tagRow['id'];
        // Feed scope fixture: a public post by someone the viewer does not follow.
        $scopeAuthorStmt = $pdo->prepare('SELECT id FROM users WHERE id <> ? AND id NOT IN (SELECT followed_id FROM follows WHERE follower_id = ?) ORDER BY id LIMIT 1');
        $scopeAuthorStmt->execute([$tempUserId, $tempUserId]);
        $scopeAuthorId = (int)$scopeAuthorStmt->fetchColumn();
        $scopeInsert = $pdo->prepare('INSERT INTO posts (user_id, title, content, visibility) VALUES (?, ?, ?, ?)');
        $scopeInsert->execute([$scopeAuthorId, '__regression_feedscope_' . bin2hex(random_bytes(4)), 'Feed scope fixture.', 'public']);
        $scopePostId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT IGNORE INTO post_tags (post_id, tag_id) VALUES (?, ?)')->execute([$scopePostId, $tagIdForFollow]);
        [$scopeSql, $scopeParams] = feed_scope_sql(['id' => $tempUserId]);
        $scopeCheck = $pdo->prepare("SELECT COUNT(*) FROM posts p WHERE p.id = ? AND $scopeSql");
        $scopeCheck->execute(array_merge([$scopePostId], $scopeParams));
        t_assert((int)$scopeCheck->fetchColumn() === 0, 'a followed tag does not widen the feed until it is followed');

        t_assert(toggle_tag_follow($pdo, $tempUserId, $tagIdForFollow) && is_following_tag($pdo, $tempUserId, $tagIdForFollow), 'following a tag records the follow');
        t_assert(count(followed_tags($pdo, $tempUserId)) === 1 && tag_follower_count($pdo, $tagIdForFollow) === 1, 'followed tags are listed with their follower count');
        $scopeCheck->execute(array_merge([$scopePostId], $scopeParams));
        t_assert((int)$scopeCheck->fetchColumn() === 1, 'a followed tag brings its posts into the signed-in feed');
        t_assert(!toggle_tag_follow($pdo, $tempUserId, $tagIdForFollow) && !is_following_tag($pdo, $tempUserId, $tagIdForFollow), 'following again unfollows the tag');
        $scopeCheck->execute(array_merge([$scopePostId], $scopeParams));
        t_assert((int)$scopeCheck->fetchColumn() === 0, 'unfollowing the tag removes its posts from the feed');
        [$anonymousSql] = feed_scope_sql(null);
        t_assert($anonymousSql === '1=1', 'signed-out feeds are not scoped to follows');
        $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$scopePostId]);
    }

    // ----- Chat attachments --------------------------------------------------
    if ($otherUserId > 0) {
        // The live socket is the fast path; the page can also post a message and
        // get it back as JSON, which is how a send that never reached the socket
        // is recovered instead of dropped.
        $messagePage = t_request($baseUrl . '/messages.php?with=' . $otherUserId, [], $tmpCookie);
        // The chat form must close before the footer's "New post" dialog. Left
        // open, it swallows that dialog and its required content field becomes
        // part of the chat form, so the browser refuses to submit Send. The
        // browser keeps the unclosed form open for the rest of the page, so the
        // markup has to balance; DOMDocument silently closes it and cannot see
        // the bug.
        $chatDoc = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $chatDoc->loadHTML($messagePage['body']);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $chatXpath = new DOMXPath($chatDoc);
        $chatForm = $chatXpath->query('//form[@data-message-form]')->item(0);
        $formOpens = substr_count($messagePage['body'], '<form');
        $formCloses = substr_count($messagePage['body'], '</form>');
        t_assert($chatForm instanceof DOMElement
            && $chatXpath->query('.//textarea[@name="body"]', $chatForm)->length === 1
            && $chatXpath->query('.//button[@type="submit"]', $chatForm)->length >= 1
            && $chatXpath->query('//dialog[@id="composer-modal"]')->length === 1
            && $formOpens > 0 && $formOpens === $formCloses,
            'the chat form closes before the footer, so the new-post dialog cannot block Send');
        $instantSend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => 'Recovered over HTTP.',
                'reply_to' => 0,
                'client_id' => 'test-client-1',
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        $instantSendData = t_json($instantSend);
        t_assert($instantSend['status'] === 200
            && ($instantSendData['ok'] ?? false) === true
            && ($instantSendData['client_id'] ?? '') === 'test-client-1'
            && (int)($instantSendData['message']['id'] ?? 0) > 0
            && ($instantSendData['message']['body'] ?? '') === 'Recovered over HTTP.',
            'a chat message posted with fetch returns the stored message instead of redirecting');
        $messagesScript = (string) file_get_contents(__DIR__ . '/../assets/messages.js');
        $roomScript = (string) file_get_contents(__DIR__ . '/../assets/room.js');
        $deliveryScript = (string) file_get_contents(__DIR__ . '/../assets/chat-delivery.js');
        t_assert(str_contains($deliveryScript, 'postOverHttp') && str_contains($deliveryScript, 'unconfirmed')
            && str_contains($messagesScript, 'KoodbookDelivery.create')
            && str_contains($roomScript, 'KoodbookDelivery.create')
            && !str_contains($deliveryScript, 'landedUrl'),
            'a chat send that never reaches the socket is resent over HTTP, from one shared script');
        $resentSend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => 'Recovered over HTTP.',
                'reply_to' => 0,
                'client_id' => 'test-client-1',
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        $resentData = t_json($resentSend);
        $clientIdRows = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE sender_id = ? AND client_id = ?');
        $clientIdRows->execute([$tempUserId, 'test-client-1']);
        t_assert($resentSend['status'] === 200
            && (int)($resentData['message']['id'] ?? 0) === (int)($instantSendData['message']['id'] ?? 0)
            && (int)$clientIdRows->fetchColumn() === 1,
            'resending a chat message with the same client id returns the stored message instead of storing a duplicate');
        $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([(int)($instantSendData['message']['id'] ?? 0)]);
        // A GIF from the chat picker is stored as the message's last line, where
        // the bubble shows the image and previews say "GIF" instead of a URL.
        $chatGif = 'https://media.giphy.com/media/' . bin2hex(random_bytes(6)) . '/giphy.gif';
        $gifSend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => 'Look at this.',
                'gif_url' => $chatGif,
                'reply_to' => 0,
                'client_id' => 'test-client-gif',
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        $gifSendData = t_json($gifSend);
        $gifBody = (string)($gifSendData['message']['body'] ?? '');
        $gifBubble = message_body_html($gifBody);
        t_assert($gifSend['status'] === 200 && $gifBody === "Look at this.\n" . $chatGif
            && str_contains($gifBubble, 'Look at this.')
            && str_contains($gifBubble, 'class="message-media message-gif"')
            && substr_count($gifBubble, $chatGif) === 1,
            'a chat GIF is stored with its caption and renders as media, not as a URL');
        t_assert(message_snippet($chatGif) === 'GIF'
            && message_snippet("Look at this.\n" . $chatGif) === 'Look at this.'
            && message_snippet('Plain words') === 'Plain words',
            'chat previews say GIF instead of printing the CDN URL');
        $gifOnlySend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => '   ',
                'gif_url' => $chatGif,
                'reply_to' => 0,
                'client_id' => 'test-client-gif-only',
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        t_assert($gifOnlySend['status'] === 200
            && (string)($gifSendData['message']['id'] ?? '') !== ''
            && (string)(t_json($gifOnlySend)['message']['body'] ?? '') === $chatGif,
            'a chat message can be just a GIF');
        $badGifSend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => 'Trying a foreign image.',
                'gif_url' => 'https://evil.example/tracker.gif',
                'reply_to' => 0,
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        t_assert($badGifSend['status'] === 422, 'the chat refuses a GIF that is not from GIPHY');
        $pdo->prepare('DELETE FROM messages WHERE sender_id = ? AND client_id IN (?, ?)')
            ->execute([$tempUserId, 'test-client-gif', 'test-client-gif-only']);
        // The composer markup keeps the field on its own row on a phone, so the
        // icons cannot squeeze the message box to a sliver.
        $chatCss = (string) file_get_contents(__DIR__ . '/../assets/style.css');
        t_assert(str_contains($chatCss, '.message-composer-field { flex: 1 1 100%; }')
            && str_contains($chatCss, '.message-composer-actions .message-send { margin-left: auto; }')
            && str_contains($messagePage['body'], 'class="composer-field"')
            && str_contains($messagePage['body'], 'data-gif-toggle'),
            'the chat composer puts the field above the icons on phones and offers a GIF picker');

        $rejectedSend = t_request($baseUrl . '/messages.php', [
            'post' => [
                'csrf_token' => t_csrf($messagePage['body']),
                'to' => $otherUserId,
                'body' => '   ',
            ],
            'headers' => ['Accept: application/json'],
        ], $tmpCookie);
        t_assert($rejectedSend['status'] === 422 && ($rejectedSend['body'][0] ?? '') === '{',
            'a refused chat send reports JSON the composer can show in place');

        $chatAttachment = [
            'path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(8)) . '.pdf',
            'name' => 'notes.pdf',
            'mime' => 'application/pdf',
            'size' => 2048,
        ];
        $attached = send_direct_message($pdo, $tempUserId, $otherUserId, '', $chatAttachment);
        t_assert((int)$attached['attachment_size'] === 2048 && $attached['attachment_kind'] === 'file', 'a message can carry a chat attachment');
        t_assert(str_contains($attached['attachment_html'], 'chat_attachment.php?id=' . (int)$attached['id'])
            && str_contains($attached['attachment_html'], 'notes.pdf') && str_contains($attached['attachment_html'], 'download=1'), 'a file attachment renders a private download link');
        $imageHtml = message_attachment_html(array_merge($attached, ['attachment_mime' => 'image/png']));
        t_assert(str_contains($imageHtml, '<img') && !str_contains($imageHtml, 'message-file'), 'image attachments render as media');
        $videoHtml = message_attachment_html(array_merge($attached, ['attachment_mime' => 'video/mp4']));
        t_assert(str_contains($videoHtml, '<video') && str_contains($videoHtml, 'controls'), 'video attachments render a player');
        t_assert(chat_attachment_kind('image/gif') === 'image' && chat_attachment_kind('video/webm') === 'video'
            && chat_attachment_kind('application/zip') === 'file' && chat_attachment_kind(null) === '', 'attachment kinds follow the mime type');
        t_assert(chat_attachment_kind('audio/webm') === 'audio' && chat_attachment_kind('audio/mp4') === 'audio', 'voice notes are audio attachments');
        $audioHtml = message_attachment_html(array_merge($attached, ['attachment_mime' => 'audio/webm']));
        t_assert(str_contains($audioHtml, '<audio') && str_contains($audioHtml, 'controls') && !str_contains($audioHtml, 'download=1'), 'voice notes render an audio player');
        $defaultIce = call_ice_servers();
        t_assert(count($defaultIce) === 1 && str_starts_with((string)($defaultIce[0]['urls'][0] ?? ''), 'stun:'), 'calls get a public STUN server by default');
        putenv('KOODBOOK_TURN_URL=turn:turn.example.test:3478,turns:turn.example.test:5349');
        putenv('KOODBOOK_TURN_USERNAME=probe-user');
        putenv('KOODBOOK_TURN_CREDENTIAL=probe-secret');
        $turnIce = call_ice_servers();
        putenv('KOODBOOK_TURN_URL');
        putenv('KOODBOOK_TURN_USERNAME');
        putenv('KOODBOOK_TURN_CREDENTIAL');
        t_assert(count($turnIce) === 2 && count($turnIce[1]['urls']) === 2
            && ($turnIce[1]['username'] ?? '') === 'probe-user' && ($turnIce[1]['credential'] ?? '') === 'probe-secret', 'a TURN relay joins the ICE list when configured');
        $emptyBodyRejected = false;
        try { validate_message_body(''); } catch (InvalidArgumentException $e) { $emptyBodyRejected = true; }
        $emptyBodyRejected = $emptyBodyRejected && validate_message_body('名前テスト', true) === '名前テスト'
            && validate_message_body('普通の文章です', true) === '普通の文章です';
        t_assert($emptyBodyRejected && validate_message_body('', true) === '', 'an attachment alone is a valid message');
        $styledBodyRejected = false;
        try { validate_message_body('𝓗𝓮𝓵𝓵𝓸 𝔀𝓸𝓻𝓵𝓭'); } catch (InvalidArgumentException $e) { $styledBodyRejected = $e->getMessage() === STYLED_TEXT_MESSAGE; }
        t_assert($styledBodyRejected, 'a chat message in a styled font is refused');

        // A finished call leaves an entry in the thread: what happened, how long
        // it lasted, and a button that starts a new call.
        $callLog = record_call_log($pdo, $tempUserId, $otherUserId, ['media' => 'video', 'status' => 'answered', 'seconds' => 192]);
        t_assert($callLog !== null
            && message_snippet((string)$callLog['body']) === 'Video call · 3:12'
            && call_log_data((string)$callLog['body'])['seconds'] === 192,
            'a finished call is stored in the thread with its duration');
        // Calls ring on any page, so the dialog and its socket settings are on
        // every signed-in page and nowhere that is not signed in.
        $feedPage = t_request($baseUrl . '/index.php', [], $tmpCookie);
        t_assert(str_contains($feedPage['body'], 'data-call-overlay')
            && str_contains($feedPage['body'], 'id="global-call-config"')
            && str_contains($feedPage['body'], 'assets/call-global.js'),
            'a signed-in page carries the call dialog so a call rings anywhere');
        $guestHome = t_request($baseUrl . '/index.php');
        t_assert(!str_contains($guestHome['body'], 'data-call-overlay')
            && !str_contains($guestHome['body'], 'assets/call-global.js'),
            'a guest page has no call dialog');
        $peerChat = t_request($baseUrl . '/messages.php?with=' . $otherUserId, [], $tmpCookie);
        t_assert(str_contains($peerChat['body'], 'data-call-start')
            && str_contains($peerChat['body'], 'assets/call-global.js')
            && !str_contains($peerChat['body'], 'assets/call.js'),
            'the chat page keeps its call button and uses the one global call script');

        $callThread = t_request($baseUrl . '/messages.php?with=' . $otherUserId, [], $tmpCookie);
        t_assert($callThread['status'] === 200
            && str_contains($callThread['body'], 'class="call-log"')
            && str_contains($callThread['body'], 'data-call-back')
            && str_contains($callThread['body'], '3:12'),
            'the call entry renders in the thread with a call-back button');
        $callSpoofRejected = false;
        try { validate_message_body(call_log_body(['status' => 'answered'])); } catch (InvalidArgumentException $e) { $callSpoofRejected = true; }
        t_assert($callSpoofRejected, 'typing the call prefix cannot fake a call entry');
        $missedText = call_log_text((array)call_log_data(call_log_body(['media' => 'audio', 'status' => 'missed'])), false);
        $cancelledText = call_log_text((array)call_log_data(call_log_body(['status' => 'cancelled'])), true);
        $missedSnippet = call_log_snippet((array)call_log_data(call_log_body(['status' => 'missed'])));
        t_assert(call_log_data('hello') === null && $missedText[0] === 'Missed call'
            && $missedText[1] === 'You did not answer'
            && $cancelledText[0] === 'Missed call' && $cancelledText[1] === 'No answer'
            && $missedSnippet === 'Missed call' && call_duration_text(3723) === '1:02:03',
            'an unanswered call reads as a missed call for the caller and the person who was called');
        if ($callLog) $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([(int)$callLog['id']]);

        $reply = send_direct_message($pdo, $tempUserId, $otherUserId, 'Quoted answer', null, (int)$attached['id']);
        t_assert(($reply['reply']['id'] ?? 0) === (int)$attached['id'] && ($reply['reply']['snippet'] ?? '') === 'Attachment',
            'a reply quotes the message it answers');
        $quoteHtml = message_reply_html($reply, true);
        $peerQuoteHtml = message_reply_html($reply, false);
        $replySender = (string)($reply['reply']['sender_name'] ?? '');
        t_assert(str_contains($quoteHtml, 'message-reply-label">You reply to ' . e($replySender) . '<')
            && str_contains($peerQuoteHtml, 'message-reply-label">Reply to ' . e($replySender) . '<')
            && !str_contains($quoteHtml, 'message-reply-name')
            && str_contains($quoteHtml, 'message-reply-preview') && str_contains($quoteHtml, 'notes.pdf'),
            'a reply labels the person being answered and previews the quoted message');
        $photoSource = send_direct_message($pdo, $tempUserId, $otherUserId, '', [
            'path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.png',
            'name' => 'shot.png', 'mime' => 'image/png', 'size' => 1024,
        ]);
        $photoQuote = message_reply_html(send_direct_message($pdo, $tempUserId, $otherUserId, 'Nice shot', null, (int)$photoSource['id']), true);
        t_assert(str_contains($photoQuote, 'message-reply-thumb') && str_contains($photoQuote, 'chat_attachment.php?id=' . (int)$photoSource['id']),
            'a reply to a photo previews the image as a thumbnail');
        $voiceSource = send_direct_message($pdo, $tempUserId, $otherUserId, '', [
            'path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.webm',
            'name' => 'voice.webm', 'mime' => 'audio/webm', 'size' => 1024,
        ]);
        $voiceQuote = message_reply_html(send_direct_message($pdo, $tempUserId, $otherUserId, 'Heard it', null, (int)$voiceSource['id']), true);
        t_assert(str_contains($voiceQuote, 'Voice message') && !str_contains($voiceQuote, '<audio'),
            'a reply to a voice note shows a voice label instead of another player');
        $strayReply = send_direct_message($pdo, $tempUserId, $otherUserId, 'Stray reply', null, 999999999);
        t_assert(($strayReply['reply'] ?? null) === null, 'a reply to a message outside the thread is dropped');

        // ----- Starting a new conversation from the messages sidebar ---------
        $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $nameStmt->execute([$otherUserId]);
        $otherName = (string)$nameStmt->fetchColumn();
        $picker = t_json(t_request($baseUrl . '/messages_people.php?q=' . urlencode($otherName), [], $tmpCookie));
        $pickerIds = array_map('intval', array_column($picker['people'] ?? [], 'id'));
        t_assert(($picker['ok'] ?? false) === true && in_array($otherUserId, $pickerIds, true)
            && !in_array($tempUserId, $pickerIds, true), 'the new-message picker finds developers and never lists yourself');
        t_assert(str_contains((string)($picker['people'][0]['url'] ?? ''), 'messages.php?with='),
            'a picker result links straight into a conversation');
        t_assert(t_request($baseUrl . '/messages_people.php?q=a')['status'] === 302,
            'the new-message picker needs a signed-in account');

        $forwarded = forward_message($pdo, (int)$attached['id'], $tempUserId, $otherUserId);
        t_assert(str_starts_with((string)$forwarded['body'], 'Forwarded message')
            && (string)($forwarded['attachment_path'] ?? '') === (string)$chatAttachment['path'],
            'forwarding copies the text and reuses the attachment file');

        // Several files on one message: the first stays in the row, the rest are
        // extra rows with their own private URL.
        $albumFiles = [
            ['path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.png', 'name' => 'first.png', 'mime' => 'image/png', 'size' => 1024],
            ['path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.png', 'name' => 'second.png', 'mime' => 'image/png', 'size' => 2048],
        ];
        $album = send_direct_message($pdo, $tempUserId, $otherUserId, '', $albumFiles);
        t_assert(count($album['attachments']) === 2 && substr_count($album['attachment_html'], '<img') === 2
            && str_contains($album['attachment_html'], 'slot=') && str_contains($album['attachment_html'], 'message-media-stack'),
            'a message can carry several photos, each with its own private URL');
        $extraForPoll = message_extra_attachments_for($pdo, [(int)$album['id']]);
        t_assert(count($extraForPoll[(int)$album['id']] ?? []) === 1,
            'polling loads the files that are not in the message row');
        $bigAlbumFiles = [];
        for ($i = 1; $i <= 6; $i++) {
            $bigAlbumFiles[] = ['path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.png', 'name' => 'photo-' . $i . '.png', 'mime' => 'image/png', 'size' => 512 * $i];
        }
        $bigAlbum = send_direct_message($pdo, $tempUserId, $otherUserId, '', $bigAlbumFiles);
        $bigAlbumHtml = (string)$bigAlbum['attachment_html'];
        t_assert(substr_count($bigAlbumHtml, 'data-gallery-item') === 6,
            'every photo in a large album is available to the image viewer');
        t_assert(str_contains($bigAlbumHtml, 'message-media-extra') && str_contains($bigAlbumHtml, 'message-media-more')
            && str_contains($bigAlbumHtml, '>+2<'),
            'a large album shows four stacked photos with a count for the rest');
        preg_match('/<span class="message-media-extra" hidden>(.*?)<\/span>/s', $bigAlbumHtml, $extraMatch);
        t_assert(($extraMatch[1] ?? '') !== '' && substr_count($extraMatch[1], 'data-gallery-item') === 2,
            'the photos beyond the fourth tile stay hidden until the viewer opens');
        $replyAlbum = send_direct_message($pdo, $tempUserId, $otherUserId, 'Two photos back', $albumFiles, (int)$album['id']);
        t_assert(count($replyAlbum['attachments']) === 2 && ($replyAlbum['reply']['id'] ?? 0) === (int)$album['id'],
            'a reply can carry several attachments and keep its quote');
        $albumForwarded = forward_message($pdo, (int)$album['id'], $tempUserId, $otherUserId);
        t_assert(count($albumForwarded['attachments'] ?? []) === 2 && substr_count($albumForwarded['attachment_html'], '<img') === 2,
            'forwarding keeps every attachment');
        delete_message($pdo, (int)$album['id'], $tempUserId);
        $leftover = $pdo->prepare('SELECT COUNT(*) FROM message_attachments WHERE message_id = ?');
        $leftover->execute([(int)$album['id']]);
        t_assert((int)$leftover->fetchColumn() === 0, 'deleting a message drops its extra attachments');
        t_assert(count(chat_upload_files(['name' => ['a.jpg', 'b.jpg'], 'type' => ['image/jpeg', 'image/jpeg'],
            'tmp_name' => ['/t/a', '/t/b'], 'error' => [0, 0], 'size' => [1, 2]])) === 2,
            'a multi-file upload field is read as a list');

        // ----- Group settings data and conversation media -------------------
        $regressionGroupId = create_group_conversation($pdo, $tempUserId, '__regression_group_' . bin2hex(random_bytes(4)), [$otherUserId]);
        $groupAvatarMembers = group_avatar_members($pdo, [$regressionGroupId], 2);
        $groupAvatarHtml = group_avatar_stack_html($groupAvatarMembers[$regressionGroupId] ?? []);
        t_assert(count($groupAvatarMembers[$regressionGroupId] ?? []) === 2
            && str_contains($groupAvatarHtml, 'data-count="2"')
            && substr_count($groupAvatarHtml, 'group-avatar-member') === 2,
            'group avatars stack two member photos');
        $groupCandidates = group_member_candidates($pdo, $regressionGroupId, '');
        $candidateIds = array_map('intval', array_column($groupCandidates, 'id'));
        t_assert(!in_array($otherUserId, $candidateIds, true) && !in_array($tempUserId, $candidateIds, true),
            'group member search leaves out people already in the group');
        $thirdStmt = $pdo->prepare('SELECT id FROM users WHERE status = ? AND id NOT IN (?, ?) ORDER BY id LIMIT 1');
        $thirdStmt->execute(['active', $tempUserId, $otherUserId]);
        $thirdUserId = (int)$thirdStmt->fetchColumn();
        if ($thirdUserId > 0) {
            t_assert(in_array($thirdUserId, $candidateIds, true) && add_group_members($pdo, $regressionGroupId, [$thirdUserId]) === 1,
                'a member can be added to a group');
            t_assert(count(room_members($pdo, $regressionGroupId)) === 3, 'adding a group member updates the member list');
        }

        $groupPhoto = send_group_message($pdo, $regressionGroupId, $tempUserId, 'Media photo', [[
            'path' => 'uploads/chat/__regression_' . bin2hex(random_bytes(6)) . '.png',
            'name' => 'group-photo.png', 'mime' => 'image/png', 'size' => 512,
        ]]);
        send_group_message($pdo, $regressionGroupId, $tempUserId, 'Reference https://example.com/group-notes?x=1.');
        $mediaItems = conversation_attachment_items($pdo, $regressionGroupId);
        $photoItems = array_values(array_filter($mediaItems, static fn(array $item): bool => $item['kind'] === 'image'));
        $linkItems = conversation_link_items($pdo, $regressionGroupId);
        t_assert(count($photoItems) === 1 && (int)$photoItems[0]['message_id'] === (int)$groupPhoto['id']
            && str_contains($photoItems[0]['url'], 'chat_attachment.php?id='), 'conversation media lists shared photos with private URLs');
        t_assert(count($linkItems) === 1 && $linkItems[0]['url'] === 'https://example.com/group-notes?x=1'
            && $linkItems[0]['host'] === 'example.com', 'conversation media extracts links from message text');

        $groupPage = t_request($baseUrl . '/messages.php?group=' . $regressionGroupId, [], $tmpCookie);
        t_assert(str_contains($groupPage['body'], 'data-room-call-start')
            && str_contains($groupPage['body'], 'data-room-call-grid')
            && str_contains($groupPage['body'], 'assets/room-call.js')
            && str_contains($groupPage['body'], '"callLimit"'),
            'a group chat offers the group video call button, panel and settings');
        t_assert($groupPage['status'] === 200 && str_contains($groupPage['body'], 'conversation-menu-panel')
            && str_contains($groupPage['body'], 'Change name') && str_contains($groupPage['body'], 'Add people')
            && str_contains($groupPage['body'], 'Photos, files &amp; links')
            && str_contains($groupPage['body'], 'group-avatar-stack'),
            'a group thread exposes its conversation options menu');
        t_assert(substr_count($groupPage['body'], 'conversation-list-menu-trigger') >= 2
            && str_contains($groupPage['body'], 'conversation-row')
            && str_contains($groupPage['body'], 'Leave group')
            && str_contains($groupPage['body'], 'Delete conversation'),
            'every inbox conversation row exposes its own options menu');
        $optionsPage = t_request($baseUrl . '/conversation_options.php?group=' . $regressionGroupId, [], $tmpCookie);
        $optionsToken = t_csrf($optionsPage['body']);
        t_assert($optionsPage['status'] === 200 && $optionsToken !== ''
            && str_contains($optionsPage['body'], 'value="rename"') && str_contains($optionsPage['body'], 'Add selected'),
            'group settings render the rename and add-people controls');

        // ----- Group chat admins --------------------------------------------
        t_assert(group_chat_role($pdo, $regressionGroupId, $tempUserId) === 'admin', 'the group creator is a chat admin');
        t_assert(group_chat_role($pdo, $regressionGroupId, $otherUserId) === 'member', 'invited members start as regular members');
        t_assert(!promote_group_admin($pdo, $regressionGroupId, $otherUserId, $tempUserId), 'a regular member cannot promote people');
        t_assert(!remove_group_member($pdo, $regressionGroupId, $otherUserId, $tempUserId), 'a regular member cannot remove people');
        t_assert(str_contains($optionsPage['body'], 'Make admin') && str_contains($optionsPage['body'], 'Chat admin')
            && str_contains($optionsPage['body'], 'Remove'), 'chat admins see promote and remove controls on members');
        t_assert(str_contains($optionsPage['body'], 'group-member-menu') && str_contains($optionsPage['body'], 'Member options')
            && str_contains($optionsPage['body'], 'data-card-menu-panel'), 'member actions live in an options menu');
        t_assert(promote_group_admin($pdo, $regressionGroupId, $tempUserId, $otherUserId)
            && group_chat_role($pdo, $regressionGroupId, $otherUserId) === 'admin', 'a chat admin can promote a member to chat admin');
        t_assert(!remove_group_member($pdo, $regressionGroupId, $tempUserId, $tempUserId), 'a chat admin cannot remove themselves');
        $fourthStmt = $pdo->prepare('SELECT id FROM users WHERE status = ? AND id NOT IN (?, ?, ?) ORDER BY id LIMIT 1');
        $fourthStmt->execute(['active', $tempUserId, $otherUserId, $thirdUserId ?: 0]);
        $fourthUserId = (int)$fourthStmt->fetchColumn();
        if ($fourthUserId > 0) {
            $addPerson = t_request($baseUrl . '/conversation_action.php', ['post' => [
                'csrf_token' => $optionsToken, 'action' => 'add_members', 'group' => $regressionGroupId,
                'member_ids' => [$fourthUserId],
            ]], $tmpCookie);
            $memberIdsAfter = array_map(static fn(array $member): int => (int)$member['id'], room_members($pdo, $regressionGroupId));
            t_assert($addPerson['status'] === 302 && in_array($fourthUserId, $memberIdsAfter, true),
                'the add-people form adds the selected member');
            t_assert(remove_group_member($pdo, $regressionGroupId, $tempUserId, $fourthUserId),
                'a chat admin can remove a group member');
            $memberIdsAfterKick = array_map(static fn(array $member): int => (int)$member['id'], room_members($pdo, $regressionGroupId));
            t_assert(!in_array($fourthUserId, $memberIdsAfterKick, true), 'a removed member is no longer in the group');
        }
        $renamedGroup = '__regression_renamed_' . bin2hex(random_bytes(4));
        $rename = t_request($baseUrl . '/conversation_action.php', ['post' => [
            'csrf_token' => $optionsToken, 'action' => 'rename', 'group' => $regressionGroupId, 'title' => $renamedGroup,
        ]], $tmpCookie);
        $renamedRow = $pdo->prepare('SELECT title FROM conversations WHERE id = ?');
        $renamedRow->execute([$regressionGroupId]);
        t_assert($rename['status'] === 302 && $renamedRow->fetchColumn() === $renamedGroup, 'a group member can rename the group');
        $mediaPage = t_request($baseUrl . '/conversation_media.php?group=' . $regressionGroupId . '&tab=photos', [], $tmpCookie);
        $linksPage = t_request($baseUrl . '/conversation_media.php?group=' . $regressionGroupId . '&tab=links', [], $tmpCookie);
        t_assert($mediaPage['status'] === 200 && $linksPage['status'] === 200
            && str_contains($mediaPage['body'], 'group-photo.png') && str_contains($mediaPage['body'], 'media-tabs'),
            'conversation media renders photo and link tabs');
        t_assert(str_contains($linksPage['body'], 'example.com') && str_contains($linksPage['body'], 'group-notes'),
            'the links tab lists a URL shared in the conversation');
        $directMenu = t_request($baseUrl . '/messages.php?with=' . $otherUserId, [], $tmpCookie);
        t_assert($directMenu['status'] === 200 && str_contains($directMenu['body'], 'Create a group with ' . e($otherName))
            && str_contains($directMenu['body'], 'Delete conversation'),
            'a direct chat offers media, create-group and delete options');
        $withGroup = t_request($baseUrl . '/group_create.php?with=' . $otherUserId, [], $tmpCookie);
        t_assert($withGroup['status'] === 200
            && str_contains($withGroup['body'], 'name="member_ids[]" value="' . $otherUserId . '" checked')
            && str_contains($withGroup['body'], 'already selected'),
            'creating a group from a direct chat preselects that person');
        $leaveToken = t_csrf($optionsPage['body']);
        $leave = t_request($baseUrl . '/conversation_action.php', ['post' => [
            'csrf_token' => $leaveToken, 'action' => 'delete', 'group' => $regressionGroupId,
        ]], $tmpCookie);
        t_assert($leave['status'] === 302 && group_conversation($pdo, $regressionGroupId, $tempUserId) === null
            && group_conversation($pdo, $regressionGroupId, $otherUserId) !== null,
            'leaving a group removes only the viewer');
        $pdo->prepare("UPDATE conversation_participants SET role = 'member' WHERE conversation_id = ?")->execute([$regressionGroupId]);
        ensure_group_admin($pdo, $regressionGroupId);
        $groupAdminCount = $pdo->prepare("SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND role = 'admin'");
        $groupAdminCount->execute([$regressionGroupId]);
        t_assert((int)$groupAdminCount->fetchColumn() === 1, 'a group with no chat admin promotes one automatically');

        t_assert(delete_message($pdo, (int)$reply['id'], $otherUserId) === false, 'only the sender can delete a message');
        t_assert(delete_message($pdo, (int)$reply['id'], $tempUserId) === true, 'the sender can delete their own message');
        $deletedRow = message_for_viewer($pdo, (int)$reply['id'], $tempUserId);
        t_assert($deletedRow !== null && $deletedRow['deleted_at'] !== null && $deletedRow['body'] === '',
            'a deleted message keeps its place with no content');
        t_assert(message_attachment_html(['id' => 1, 'attachment_path' => 'x', 'deleted_at' => '2026-01-01 00:00:00']) === '',
            'a deleted message shows no attachment');
        $deletedPayload = message_payload(message_for_viewer($pdo, (int)$reply['id'], $tempUserId));
        t_assert($deletedPayload['deleted'] === true && $deletedPayload['attachment_html'] === '', 'deleted messages render as removed');
        t_assert(message_snippet('', 'uploads/chat/x.png') === 'Attachment' && message_snippet('  hi  ') === 'hi',
            'quotes fall back to an attachment label for empty bodies');
        t_assert(message_actions_html(['id' => 5, 'deleted' => true, 'sender_id' => 1, 'body' => 'x'], 1, ['with' => 2]) === ''
            && message_actions_html(['id' => 5, 'deleted' => false, 'sender_id' => 1, 'body' => 'x'], 1, ['with' => 2]) !== '',
            'a message that arrives already deleted offers no reply control');
        $ownActions = message_actions_html(['id' => 5, 'deleted' => false, 'sender_id' => 1, 'body' => 'x', 'sender_name' => 'Me'], 1, ['with' => 2]);
        $peerActions = message_actions_html(['id' => 6, 'deleted' => false, 'sender_id' => 2, 'body' => 'y', 'sender_name' => 'Them'], 1, ['with' => 2]);
        t_assert(str_contains($ownActions, 'data-actions-menu') && str_contains($ownActions, '>Delete<')
            && !str_contains($peerActions, '>Delete<'), 'message actions live in a menu, with delete only on your own messages');
        t_assert(str_contains($peerActions, '>Report<') && str_contains($peerActions, 'report.php?type=message')
            && !str_contains($ownActions, '>Report<'), 'reporting sits in the message menu and only for other people\'s messages');
        t_assert(str_contains($ownActions, 'data-confirm="Delete this message') && !str_contains($peerActions, 'data-confirm='),
            'deleting a message asks for confirmation in the styled dialog');

        // A reply to a message that is deleted afterwards keeps its place but not its text.
        $source = send_direct_message($pdo, $tempUserId, $otherUserId, 'Quote source');
        $answer = send_direct_message($pdo, $otherUserId, $tempUserId, 'Answer', null, (int)$source['id']);
        delete_message($pdo, (int)$source['id'], $tempUserId);
        $quoteFetch = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql() . ' WHERE m.id = ?');
        $quoteFetch->execute([(int)$answer['id']]);
        $answerAfter = message_payload($quoteFetch->fetch());
        t_assert(($answerAfter['reply']['deleted'] ?? false) === true && ($answerAfter['reply']['snippet'] ?? '') === 'Deleted message',
            'a reply to a deleted message shows it as deleted');

        // Emoji reactions: one per person, replacing and toggling.
        $reactionSource = send_direct_message($pdo, $tempUserId, $otherUserId, 'React to me');
        $reactionId = (int)$reactionSource['id'];
        $firstReaction = toggle_message_reaction($pdo, $reactionId, $otherUserId, '❤️');
        t_assert(count($firstReaction) === 1 && $firstReaction[0]['emoji'] === '❤️'
            && $firstReaction[0]['count'] === 1 && $firstReaction[0]['mine'] === true,
            'a reaction is stored and returned for the person who reacted');
        $otherView = message_reactions_for($pdo, [$reactionId], $tempUserId);
        t_assert(($otherView[$reactionId][0]['mine'] ?? true) === false, 'someone else does not own the reaction');
        t_assert(message_reactions_html(message_payload($reactionSource, $otherView)) !== '', 'reactions render as chips');

        toggle_message_reaction($pdo, $reactionId, $tempUserId, '❤️');
        $shared = message_reactions_for($pdo, [$reactionId], $tempUserId);
        t_assert(($shared[$reactionId][0]['count'] ?? 0) === 2, 'a second person adds to the reaction count');

        toggle_message_reaction($pdo, $reactionId, $tempUserId, '👍');
        $replaced = message_reactions_for($pdo, [$reactionId], $tempUserId);
        $myPick = null;
        foreach ($replaced[$reactionId] as $one) if ($one['mine']) $myPick = $one['emoji'];
        t_assert($myPick === '👍' && count($replaced[$reactionId]) === 2, 'picking another emoji replaces your reaction');

        toggle_message_reaction($pdo, $reactionId, $tempUserId, '👍');
        $removed = message_reactions_for($pdo, [$reactionId], $tempUserId);
        t_assert(count($removed[$reactionId]) === 1 && ($removed[$reactionId][0]['mine'] ?? true) === false,
            'picking your own reaction again removes it');

        $unknownEmoji = false;
        try { toggle_message_reaction($pdo, $reactionId, $tempUserId, '🚀'); } catch (InvalidArgumentException $e) { $unknownEmoji = true; }
        t_assert($unknownEmoji, 'only the offered emoji can be used');
        $deletedReaction = false;
        try { toggle_message_reaction($pdo, (int)$reply['id'], $tempUserId, '❤️'); } catch (InvalidArgumentException $e) { $deletedReaction = true; }
        t_assert($deletedReaction, 'a deleted message cannot be reacted to');
        t_assert((message_payload(['id' => 1, 'body' => 'x']))['reactions'] === [] && message_reactions_html(['reactions' => []]) === '',
            'messages without reactions start empty');
        delete_message($pdo, $reactionId, $tempUserId);
        t_assert(message_reactions_for($pdo, [$reactionId], $tempUserId) === [],
            'a deleted message reports no reactions, so a poll cannot restore its chips');
        t_assert(delete_conversation_for_user($pdo, (int)$attached['conversation_id'], $tempUserId)
            && find_direct_conversation($pdo, $tempUserId, $otherUserId) === null,
            'deleting a direct conversation removes it for both people');
        $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([(int)$attached['id']]);
        $pdo->prepare('DELETE FROM conversation_participants WHERE conversation_id = ? AND user_id IN (?, ?)')
            ->execute([(int)$attached['conversation_id'], $tempUserId, $otherUserId]);
        $pdo->prepare('DELETE FROM conversations WHERE id = ?')->execute([(int)$attached['conversation_id']]);
    }

    $defaultAvatar = avatar_html(null, 'No Photo');
    t_assert(str_contains($defaultAvatar, 'assets/default-avatar.svg') && str_contains($defaultAvatar, 'alt="No Photo"')
        && is_file(__DIR__ . '/../assets/default-avatar.svg'),
        'an account without a profile photo gets the default avatar image');
    $removedPhoto = profile_media_changes(['remove_photo' => '1']);
    t_assert(array_key_exists('profile_picture', $removedPhoto) && $removedPhoto['profile_picture'] === null,
        'removing a profile photo clears it, so the default avatar comes back');

    if (function_exists('imagecreatetruecolor') && function_exists('imagewebp')) {
        $imageFixture = 'uploads/__regression_' . bin2hex(random_bytes(4)) . '.png';
        $imageAbsolute = upload_absolute_path($imageFixture);
        $image = imagecreatetruecolor(1000, 600);
        imagepng($image, $imageAbsolute);
        imagedestroy($image);
        $srcset = image_srcset($imageFixture);
        t_assert(!file_exists(upload_absolute_path(preg_replace('/\.png$/', '-480.webp', $imageFixture))), 'rendering a srcset generates no variants');
        t_assert(str_contains($srcset, $imageFixture), 'srcset falls back to the original while variants are missing');

        $variants = generate_image_variants($imageFixture);
        t_assert(isset($variants[480], $variants[960]), 'image uploads produce responsive WebP variants');
        t_assert(file_exists(upload_absolute_path(preg_replace('/\.png$/', '-480.webp', $imageFixture))), '480px variant exists on disk');
        t_assert(isset($variants[160]) && file_exists(upload_absolute_path(preg_replace('/\.png$/', '-160.webp', $imageFixture))), 'uploads also get a 160px avatar/thumbnail variant');
        $avatarHtml = avatar_html($imageFixture, 'Regression');
        t_assert(str_contains($avatarHtml, 'srcset=') && str_contains($avatarHtml, '-160.webp') && str_contains($avatarHtml, 'loading="lazy"'),
            'avatars offer the small variant instead of the full upload');

        $chatImageHtml = chat_image_tag(['url' => url('chat_attachment.php?id=1'), 'path' => $imageFixture], 'Photo');
        t_assert(str_contains($chatImageHtml, 'size=480') && str_contains($chatImageHtml, '480w'), 'chat photos offer sized WebP variants');
        t_assert(str_contains(responsive_image_tag($imageFixture, 'Eager', '100vw', true), 'fetchpriority="high"'),
            'the eager lead image gets fetch priority');

        $backfillFolder = 'uploads/__regression_backfill_' . bin2hex(random_bytes(4));
        if (!is_dir(upload_absolute_path($backfillFolder))) mkdir(upload_absolute_path($backfillFolder), 0755, true);
        $backfillImage = imagecreatetruecolor(1000, 600);
        imagepng($backfillImage, upload_absolute_path($backfillFolder . '/legacy.png'));
        imagedestroy($backfillImage);
        $backfill = backfill_image_variants($backfillFolder);
        t_assert($backfill['scanned'] === 1 && $backfill['with_variants'] === 1, 'backfill inspects existing uploads');
        t_assert(file_exists(upload_absolute_path($backfillFolder . '/legacy-960.webp')), 'backfill writes missing variants');

        // ----- Upload lifecycle: orphan audit, EXIF orientation, disk usage
        $lifecycleFolder = 'uploads/__regression_lifecycle_' . bin2hex(random_bytes(4));
        if (!is_dir(upload_absolute_path($lifecycleFolder))) mkdir(upload_absolute_path($lifecycleFolder), 0755, true);
        $keptImage = $lifecycleFolder . '/kept.png';
        $orphanImage = $lifecycleFolder . '/orphan.png';
        $freshImage = $lifecycleFolder . '/fresh.png';
        foreach ([$keptImage, $orphanImage, $freshImage] as $fixture) {
            $canvas = imagecreatetruecolor(1000, 600);
            imagepng($canvas, upload_absolute_path($fixture));
            imagedestroy($canvas);
        }
        generate_image_variants($keptImage);
        $lifecycleInsert = $pdo->prepare('INSERT INTO posts (user_id, title, content, image) VALUES (?, ?, ?, ?)');
        $lifecycleInsert->execute([$tempUserId, '__regression_lifecycle_' . bin2hex(random_bytes(4)), 'Lifecycle fixture.', $keptImage]);
        $lifecyclePostId = (int)$pdo->lastInsertId();

        $lifecycleAudit = audit_uploads($pdo, $lifecycleFolder);
        // The kept 1000px upload gets one variant per width smaller than it.
        $expectedVariants = count(array_filter(IMAGE_VARIANT_WIDTHS, static fn(int $width): bool => $width < 1000));
        t_assert($lifecycleAudit['files'] === 3 + $expectedVariants && count($lifecycleAudit['orphaned']) === 2, 'upload audit separates referenced files and variants from orphans');
        t_assert(isset($lifecycleAudit['orphaned'][$orphanImage]) && !isset($lifecycleAudit['orphaned'][$keptImage]), 'a referenced upload and its variants are never orphaned');

        $lifecycleUsage = upload_disk_usage($pdo, $lifecycleFolder);
        $ownerRow = null;
        foreach ($lifecycleUsage['users'] as $row) {
            if ($row['id'] === $tempUserId) $ownerRow = $row;
        }
        t_assert($ownerRow !== null && $ownerRow['files'] === 1 + $expectedVariants && $lifecycleUsage['orphaned_files'] === 2, 'disk usage attributes an upload and its variants to the author');

        $lifecycleDryRun = prune_orphaned_uploads($pdo, $lifecycleFolder, false, 0);
        t_assert(count($lifecycleDryRun['deleted']) === 2 && file_exists(upload_absolute_path($orphanImage)), 'a dry run reports orphans without deleting them');

        $lifecycleGuarded = prune_orphaned_uploads($pdo, $lifecycleFolder, true, 3600);
        t_assert($lifecycleGuarded['deleted'] === [] && file_exists(upload_absolute_path($orphanImage)), 'fresh uploads are protected by the age guard');

        $lifecyclePruned = prune_orphaned_uploads($pdo, $lifecycleFolder, true, 0);
        t_assert(count($lifecyclePruned['deleted']) === 2 && !file_exists(upload_absolute_path($orphanImage)) && file_exists(upload_absolute_path($keptImage)), 'applying the cleanup deletes only orphaned uploads');

        $exifImage = $lifecycleFolder . '/exif.jpg';
        $canvas = imagecreatetruecolor(40, 20);
        imagejpeg($canvas, upload_absolute_path($exifImage), 90);
        imagedestroy($canvas);
        $jpegBytes = (string)file_get_contents(upload_absolute_path($exifImage));
        $tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', 6) . "\0\0" . pack('V', 0);
        $app1 = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;
        file_put_contents(upload_absolute_path($exifImage), substr($jpegBytes, 0, 2) . $app1 . substr($jpegBytes, 2));
        $exifBefore = getimagesize(upload_absolute_path($exifImage));
        t_assert(normalise_image_orientation($exifImage), 'an EXIF-rotated JPEG is rewritten');
        $exifAfter = getimagesize(upload_absolute_path($exifImage));
        t_assert($exifBefore[0] === 40 && $exifBefore[1] === 20 && $exifAfter[0] === 20 && $exifAfter[1] === 40, 'EXIF orientation is baked into the stored pixels');
        t_assert(!normalise_image_orientation($exifImage) && !normalise_image_orientation($keptImage), 'upright JPEGs and PNGs are left untouched');

        $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$lifecyclePostId]);
        foreach (glob(upload_absolute_path($lifecycleFolder) . '/*') ?: [] as $leftover) @unlink($leftover);
        @rmdir(upload_absolute_path($lifecycleFolder));
    }

    // ----- Live badge, digest grouping, and reversible moderation ---------
    $unread = t_request($baseUrl . '/notifications_unread.php', [], $tmpCookie);
    $unreadJson = t_json($unread);
    t_assert($unread['status'] === 200 && ($unreadJson['count'] ?? 0) >= 2, 'unread endpoint reports the badge count');
    $notificationsPage = t_request($baseUrl . '/notifications.php', [], $tmpCookie);
    t_assert(str_contains($notificationsPage['body'], 'notification-digest'), 'notification center renders grouped unread activity');
    t_assert(str_contains($notificationsPage['body'], 'read_group=like'), 'digest links to the grouped-read action');
    $groupRead = t_request($baseUrl . '/notifications.php?read_group=like&post_id=' . $notificationPostId, [], $tmpCookie);
    t_assert($groupRead['status'] === 302, 'grouped-read action redirects');
    $afterGroup = t_request($baseUrl . '/notifications_unread.php', [], $tmpCookie);
    $afterGroupJson = t_json($afterGroup);
    t_assert(($afterGroupJson['count'] ?? -1) === 0, 'grouped-read action clears the digest count');

    $removalTitle = '__regression_removal_' . bin2hex(random_bytes(4));
    $removalInsert = $pdo->prepare('INSERT INTO posts (user_id, title, content) VALUES (?, ?, ?)');
    $removalInsert->execute([$tempUserId, $removalTitle, 'Temporary moderation snapshot post.']);
    $removalPostId = (int)$pdo->lastInsertId();
    $removalComment = $pdo->prepare('INSERT INTO comments (post_id, user_id, comment) VALUES (?, ?, ?)');
    $removalComment->execute([$removalPostId, $tempUserId, 'Comment kept in the removal snapshot.']);
    $keptCommentId = (int)$pdo->lastInsertId();
    admin_remove_post($pdo, $removalPostId, $tempUserId, 'Regression removal reason');
    $removalStmt = $pdo->prepare("SELECT id FROM moderation_removals WHERE target_type = 'post' AND target_id = ? ORDER BY id DESC LIMIT 1");
    $removalStmt->execute([$removalPostId]);
    $removalId = (int)$removalStmt->fetchColumn();
    $deletedCheck = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE id = ?');
    $deletedCheck->execute([$removalPostId]);
    t_assert($removalId > 0 && (int)$deletedCheck->fetchColumn() === 0, 'moderated post is snapshotted and removed');
    t_assert(admin_restore_removal($pdo, $removalId, $tempUserId), 'moderated post can be restored');
    $restoredPost = $pdo->prepare('SELECT title FROM posts WHERE id = ?');
    $restoredPost->execute([$removalPostId]);
    t_assert(($restoredPost->fetchColumn() ?: '') === $removalTitle, 'restored post keeps its content');
    $restoredComment = $pdo->prepare('SELECT comment FROM comments WHERE id = ?');
    $restoredComment->execute([$keptCommentId]);
    t_assert($restoredComment->fetchColumn() === 'Comment kept in the removal snapshot.', 'restore brings back dependent comments');

    // ----- Email notifications --------------------------------------------
    // The fixture account is signed in and confirmed, so it can receive email.
    $setPrefs = $pdo->prepare('UPDATE users SET email_notifications = 1, email_notify_likes = 1, email_notify_comments = 1, email_notify_answers = 1, email_notify_follows = 1, email_notify_invites = 1 WHERE id = ?');
    $setPrefs->execute([$tempUserId]);
    $mailBefore = (string)file_get_contents(mail_log_path());
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $postId);
    $likeMail = substr((string)file_get_contents(mail_log_path()), strlen($mailBefore));
    t_assert(str_contains($likeMail, 'liked your post') && str_contains($likeMail, $tempEmail) && str_contains($likeMail, 'unsubscribe.php'), 'an opted-in like emails the post owner with an unsubscribe link');

    $pdo->prepare('UPDATE users SET email_notify_likes = 0 WHERE id = ?')->execute([$tempUserId]);
    $mailBefore = (string)file_get_contents(mail_log_path());
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $postId);
    t_assert((string)file_get_contents(mail_log_path()) === $mailBefore, 'turning off like emails stops them');

    $pdo->prepare('UPDATE users SET email_notifications = 0, email_notify_likes = 1 WHERE id = ?')->execute([$tempUserId]);
    $mailBefore = (string)file_get_contents(mail_log_path());
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $postId);
    t_assert((string)file_get_contents(mail_log_path()) === $mailBefore, 'the master switch silences every activity email');

    // Repeat activity on one post collapses into a single email per window.
    $collapseStmt = $pdo->prepare('INSERT INTO posts (user_id, title, content) VALUES (?, ?, ?)');
    $collapseStmt->execute([$tempUserId, '__regression_collapse_' . bin2hex(random_bytes(4)), 'Collapse window post.']);
    $collapsePostId = (int)$pdo->lastInsertId();
    $setPrefs->execute([$tempUserId]);
    $mailBefore = (string)file_get_contents(mail_log_path());
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $collapsePostId);
    $firstLikeMail = substr((string)file_get_contents(mail_log_path()), strlen($mailBefore));
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $collapsePostId);
    $thirdUserStmt = $pdo->prepare('SELECT id FROM users WHERE id <> ? AND id <> ? ORDER BY id LIMIT 1');
    $thirdUserStmt->execute([$tempUserId, $otherUserId]);
    $thirdUserId = (int)$thirdUserStmt->fetchColumn();
    if ($thirdUserId > 0) create_notification($pdo, $tempUserId, $thirdUserId, 'like', $collapsePostId);
    $afterRepeats = substr((string)file_get_contents(mail_log_path()), strlen($mailBefore));
    t_assert(str_contains($firstLikeMail, 'liked your post') && $afterRepeats === $firstLikeMail, 'repeat likes on one post collapse into one email');
    create_notification($pdo, $tempUserId, $otherUserId, 'comment', $collapsePostId);
    $afterComment = substr((string)file_get_contents(mail_log_path()), strlen($mailBefore));
    t_assert(str_contains($afterComment, 'commented on your post') && $afterComment !== $firstLikeMail, 'comments collapse separately from likes');

    $prefPage = t_request($baseUrl . '/settings.php?tab=notifications', [], $tmpCookie);
    t_assert(str_contains($prefPage['body'], 'name="email_notify_likes"'), 'settings offer per-activity email preferences');
    $prefSave = t_request($baseUrl . '/settings.php', ['post' => [
        'csrf_token' => t_csrf($prefPage['body']),
        'action' => 'notifications',
        'email_notifications' => '1',
        'email_digest' => '1',
        'email_notify_comments' => '1',
    ]], $tmpCookie);
    t_assert($prefSave['status'] === 302, 'saving email preferences redirects');
    $prefStmt = $pdo->prepare('SELECT email_notifications, email_digest, email_notify_likes, email_notify_comments FROM users WHERE id = ?');
    $prefStmt->execute([$tempUserId]);
    $prefRow = $prefStmt->fetch() ?: [];
    t_assert((int)($prefRow['email_notifications'] ?? 0) === 1 && (int)($prefRow['email_digest'] ?? 0) === 1 && (int)($prefRow['email_notify_likes'] ?? 1) === 0 && (int)($prefRow['email_notify_comments'] ?? 0) === 1, 'saved preferences keep checked boxes and clear unchecked ones');

    // ----- One-click unsubscribe from an activity email --------------------
    $pdo->prepare('UPDATE users SET email_notify_likes = 1 WHERE id = ?')->execute([$tempUserId]);
    $unsubscribeLink = unsubscribe_url($pdo, $tempUserId, 'likes');
    parse_str((string)parse_url($unsubscribeLink, PHP_URL_QUERY), $unsubParams);
    t_assert(str_contains($unsubscribeLink, 'unsubscribe.php?') && strlen((string)($unsubParams['s'] ?? '')) === 64, 'activity emails carry a signed unsubscribe link');
    $unsubPage = t_request($baseUrl . '/unsubscribe.php?' . http_build_query($unsubParams));
    t_assert($unsubPage['status'] === 200 && str_contains($unsubPage['body'], 'likes on your posts'), 'the unsubscribe link opens a confirmation page');
    $unsubDone = t_request($baseUrl . '/unsubscribe.php', ['post' => $unsubParams]);
    $likesLeft = $pdo->prepare('SELECT email_notify_likes FROM users WHERE id = ?');
    $likesLeft->execute([$tempUserId]);
    t_assert($unsubDone['status'] === 200 && (int)$likesLeft->fetchColumn() === 0, 'the unsubscribe link turns that activity email off without signing in');
    $tampered = t_request($baseUrl . '/unsubscribe.php?u=' . (int)($unsubParams['u'] ?? 0) . '&k=likes&s=' . str_repeat('0', 64));
    t_assert($tampered['status'] === 404, 'a forged unsubscribe link is refused');
    $prefAfter = t_request($baseUrl . '/settings.php?tab=notifications', [], $tmpCookie);
    t_assert((bool)preg_match('/name="email_notify_likes" value="1"\s+checked/', $prefAfter['body']) === false, 'settings show the unsubscribed activity as off');

    // ----- Daily digest ----------------------------------------------------
    $setPrefs->execute([$tempUserId]);
    $pdo->prepare('UPDATE users SET email_digest = 1, digest_sent_at = NULL WHERE id = ?')->execute([$tempUserId]);
    $mailBefore = (string)file_get_contents(mail_log_path());
    create_notification($pdo, $tempUserId, $otherUserId, 'like', $postId);
    t_assert((string)file_get_contents(mail_log_path()) === $mailBefore, 'digest accounts receive no per-event email');

    $digestUser = static function () use ($pdo, $tempUserId): array {
        $stmt = $pdo->prepare('SELECT id, name, email, email_notifications, email_digest, digest_sent_at, email_notify_likes, email_notify_comments, email_notify_answers, email_notify_follows, email_notify_invites FROM users WHERE id = ?');
        $stmt->execute([$tempUserId]);
        return $stmt->fetch() ?: [];
    };
    t_assert(send_email_digest($pdo, $digestUser()) === true, 'the digest sends one summary email');
    $digestMail = substr((string)file_get_contents(mail_log_path()), strlen($mailBefore));
    t_assert(str_contains($digestMail, 'liked your post') && str_contains($digestMail, 'Koodbook digest'), 'the digest lists activity since the last one');
    $afterFirstDigest = (string)file_get_contents(mail_log_path());
    t_assert(send_email_digest($pdo, $digestUser()) === null && (string)file_get_contents(mail_log_path()) === $afterFirstDigest, 'a digest with nothing new sends nothing');
    $digestRun = run_email_digests($pdo);
    t_assert($digestRun['failed'] === 0 && $digestRun['sent'] === 0 && $digestRun['skipped'] >= 1, 'the digest runner skips accounts with nothing new');

    // ----- @mentions -------------------------------------------------------
    $mentionName = 'Regression Test';
    t_assert((mention_map('Thanks @' . $mentionName . ' for the review.')[strtolower($mentionName)] ?? 0) === $tempUserId,
        'an @mention resolves to the named account');
    $mentionHtml = mention_links('Hi @' . $mentionName . ', write to me@' . $mentionName);
    t_assert(str_contains($mentionHtml, 'class="mention" href="') && str_contains($mentionHtml, 'profile.php?id=' . $tempUserId),
        'a mention becomes a link to that profile');
    t_assert(substr_count($mentionHtml, 'class="mention"') === 1,
        'an @ inside an email address is not treated as a mention');
    t_assert(str_contains(render_markdown('Ping @' . $mentionName), 'profile.php?id=' . $tempUserId),
        'mentions in Markdown posts link to the profile');
    t_assert(!str_contains(render_markdown("```\nPing @" . $mentionName . "\n```"), 'profile.php?id=' . $tempUserId),
        'mentions inside a code block stay code');
    $mentionActor = $otherUserId > 0 ? $otherUserId : 1;
    $pdo->prepare("DELETE FROM notifications WHERE type = 'mention' AND post_id = ?")->execute([$postId]);
    notify_mentions($pdo, 'Thanks @' . $mentionName, $mentionActor, $postId);
    $mentionCount = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND type = 'mention' AND post_id = ?");
    $mentionCount->execute([$tempUserId, $postId]);
    t_assert((int)$mentionCount->fetchColumn() === 1, 'a mention creates one notification');
    notify_mentions($pdo, 'Again @' . $mentionName, $mentionActor, $postId, null, null, [$tempUserId]);
    $mentionCount->execute([$tempUserId, $postId]);
    t_assert((int)$mentionCount->fetchColumn() === 1, 'a mention skips people already notified about the item');
    notify_mentions($pdo, 'Me @' . $mentionName, $tempUserId, $postId);
    $mentionCount->execute([$tempUserId, $postId]);
    t_assert((int)$mentionCount->fetchColumn() === 1, 'a mention never notifies its author');
    $mentionPage = t_request($baseUrl . '/notifications.php', [], $tmpCookie);
    t_assert(str_contains($mentionPage['body'], 'mentioned you') && str_contains($mentionPage['body'], 'filter=mentions'),
        'the notification centre labels mentions and offers their filter');
    t_assert(notification_email_kind('mention') === 'comments', 'mention emails use the comments opt-in');
    $primaryAdminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
    t_assert($primaryAdminId > 0 && (mention_map('Ping @admin')['admin'] ?? 0) === $primaryAdminId,
        '@admin resolves to the site administrator');
    t_assert((mention_map('Ping @Admin')['admin'] ?? 0) === $primaryAdminId,
        'the @admin alias ignores capitalisation');
    t_assert(str_contains(mention_links('Ping @Admin'), 'profile.php?id=' . $primaryAdminId),
        'the @Admin alias links to the administrator profile');
    $adminMentionSearch = t_request($baseUrl . '/mention_search.php?q=adm', [], $tmpCookie);
    $adminSuggestions = array_column(t_json($adminMentionSearch)['users'] ?? [], 'name');
    t_assert(in_array('admin', $adminSuggestions, true), 'the @admin alias appears in mention suggestions');

    // ----- @mention autocomplete --------------------------------------------
    $mentionSearch = t_request($baseUrl . '/mention_search.php?q=' . urlencode('Regression T'), [], $tmpCookie);
    $mentionSuggestions = array_map('intval', array_column(t_json($mentionSearch)['users'] ?? [], 'id'));
    t_assert($mentionSearch['status'] === 200 && in_array($tempUserId, $mentionSuggestions, true),
        'mention suggestions find a display name with spaces');
    $guestMentionSearch = t_request($baseUrl . '/mention_search.php?q=Reg');
    t_assert($guestMentionSearch['status'] === 401, 'mention suggestions need a signed-in viewer');
    t_assert(str_contains($indexPage['body'], 'data-mention-input') && str_contains($postPage['body'], 'data-mention-input'),
        'post and comment fields opt into mention autocomplete');

    // ----- Welcome notification --------------------------------------------
    $pdo->prepare("DELETE FROM notifications WHERE recipient_id = ? AND type = 'welcome'")->execute([$tempUserId]);
    create_welcome_notification($pdo, $tempUserId);
    $welcomeStmt = $pdo->prepare("SELECT type, message FROM notifications WHERE recipient_id = ? AND type = 'welcome' ORDER BY id DESC LIMIT 1");
    $welcomeStmt->execute([$tempUserId]);
    $welcomeRow = $welcomeStmt->fetch();
    t_assert(($welcomeRow['type'] ?? '') === 'welcome' && trim((string)($welcomeRow['message'] ?? '')) !== '',
        'a new account gets a welcome notification with its own message');
    t_assert(notification_link(['type' => 'welcome', 'actor_id' => $tempUserId]) === 'onboarding.php',
        'the welcome notification points at the onboarding checklist');
    $welcomePage = t_request($baseUrl . '/notifications.php', [], $tmpCookie);
    t_assert(str_contains($welcomePage['body'], 'Welcome to the community') && str_contains($welcomePage['body'], 'notification-note'),
        'the welcome notification renders as a message from Koodbook');

    // ----- Unverified accounts stay out of user search ---------------------
    $unverifiedName = '__regression_search_' . bin2hex(random_bytes(3));
    $pdo->prepare('INSERT INTO users (name, email, password) VALUES (?, ?, ?)')
        ->execute([$unverifiedName, strtolower($unverifiedName) . '@example.com', password_hash('Regression123!', PASSWORD_DEFAULT)]);
    $unverifiedId = (int)$pdo->lastInsertId();
    $fixUserIds[] = $unverifiedId;
    $hiddenSearch = t_request($baseUrl . '/search.php?type=users&q=' . urlencode($unverifiedName));
    t_assert($hiddenSearch['status'] === 200 && !str_contains($hiddenSearch['body'], 'profile.php?id=' . $unverifiedId),
        'an unverified account does not appear in user search');
    $hiddenMentionSearch = t_request($baseUrl . '/mention_search.php?q=' . urlencode($unverifiedName), [], $tmpCookie);
    t_assert(!str_contains($hiddenMentionSearch['body'], (string)$unverifiedId),
        'an unverified account is never suggested for mentions');
    $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = ?')->execute([$unverifiedId]);
    $shownSearch = t_request($baseUrl . '/search.php?type=users&q=' . urlencode($unverifiedName));
    t_assert(str_contains($shownSearch['body'], 'profile.php?id=' . $unverifiedId),
        'a verified account appears in user search');

    // ----- Admin prefix on every name surface ------------------------------
    $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$tempUserId]);
    $pdo->prepare("INSERT INTO notifications (recipient_id, actor_id, type) VALUES (?, ?, 'follow')")->execute([$tempUserId, $tempUserId]);
    $adminNotifications = t_request($baseUrl . '/notifications.php', [], $tmpCookie);
    t_assert(str_contains($adminNotifications['body'], '<strong><span class="user-name is-admin">Admin Regression Test</span></strong>'),
        'notifications prefix an administrator username with Admin');
    $adminDevelopers = t_request($baseUrl . '/developers.php');
    t_assert(str_contains($adminDevelopers['body'], '<strong class="developer-name"><span class="user-name is-admin">Admin Regression Test</span></strong>'),
        'the developer listing prefixes an administrator username with Admin');
    $adminSearch = t_request($baseUrl . '/search.php?q=Regression&type=users');
    t_assert(str_contains($adminSearch['body'], '<strong class="developer-name"><span class="user-name is-admin">Admin <mark>Regression</mark> Test</span></strong>'),
        'developer search results use the same admin username treatment as the listing');
    t_assert(!str_contains($adminSearch['body'], 'admin-badge'), 'no admin badge is rendered anywhere');

    // ----- Admin bulk post deletion ----------------------------------------
    $bulkPrefix = '__regression_bulk_' . bin2hex(random_bytes(3));
    $bulkInsert = $pdo->prepare("INSERT INTO posts (user_id, title, content) VALUES (?, ?, 'Bulk delete fixture.')");
    $bulkIds = [];
    for ($i = 1; $i <= 2; $i++) {
        $bulkInsert->execute([$tempUserId, $bulkPrefix . '_' . $i]);
        $bulkIds[] = (int)$pdo->lastInsertId();
    }
    $bulkPage = t_request($baseUrl . '/admin/posts.php?q=' . urlencode($bulkPrefix), [], $tmpCookie);
    t_assert($bulkPage['status'] === 200
        && str_contains($bulkPage['body'], 'data-select-all-posts')
        && substr_count($bulkPage['body'], 'name="post_ids[]"') === 2
        && str_contains($bulkPage['body'], 'form="bulk-posts"'),
        'admin post rows carry checkboxes for bulk deletion');
    $bulkDelete = t_request($baseUrl . '/admin/posts.php', ['post' => [
        'csrf_token' => t_csrf($bulkPage['body']),
        'action' => 'bulk_delete',
        'post_ids' => $bulkIds,
    ]], $tmpCookie);
    $bulkLeft = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE id IN (?, ?)');
    $bulkLeft->execute($bulkIds);
    t_assert($bulkDelete['status'] === 302 && (int)$bulkLeft->fetchColumn() === 0,
        'bulk deletion removes every selected post');
    $pdo->prepare("DELETE FROM moderation_removals WHERE target_type = 'post' AND target_id IN (?, ?)")->execute($bulkIds);

    // ----- Admin direct notifications --------------------------------------
    $notifyTarget = $otherUserId > 0 ? $otherUserId : 1;
    $pdo->prepare("DELETE FROM notifications WHERE type = 'admin_notice' AND actor_id = ?")->execute([$tempUserId]);
    $notifyForm = t_request($baseUrl . '/admin/notify.php', [], $tmpCookie);
    t_assert($notifyForm['status'] === 200 && str_contains($notifyForm['body'], 'name="message"') && str_contains($notifyForm['body'], 'name="audience"'),
        'admins get a direct notification form');
    $noticeSend = t_request($baseUrl . '/admin/notify.php', ['post' => [
        'csrf_token' => t_csrf($notifyForm['body']),
        'user_id' => $notifyTarget,
        'message' => 'Regression admin notice.',
    ]], $tmpCookie);
    $noticeStmt = $pdo->prepare("SELECT message FROM notifications WHERE type = 'admin_notice' AND actor_id = ? AND recipient_id = ? ORDER BY id DESC LIMIT 1");
    $noticeStmt->execute([$tempUserId, $notifyTarget]);
    $noticeRow = $noticeStmt->fetch();
    t_assert($noticeSend['status'] === 302 && ($noticeRow['message'] ?? '') === 'Regression admin notice.',
        'a direct notification reaches the chosen user with its message');
    $everyoneSend = t_request($baseUrl . '/admin/notify.php', ['post' => [
        'csrf_token' => t_csrf($notifyForm['body']),
        'audience' => 'all',
        'message' => 'Regression broadcast.',
    ]], $tmpCookie);
    $broadcast = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE type = 'admin_notice' AND actor_id = ? AND message = 'Regression broadcast.'");
    $broadcast->execute([$tempUserId]);
    $selfNotified = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE type = 'admin_notice' AND actor_id = ? AND recipient_id = ? AND message = 'Regression broadcast.'");
    $selfNotified->execute([$tempUserId, $tempUserId]);
    t_assert($everyoneSend['status'] === 302 && (int)$broadcast->fetchColumn() >= 2 && (int)$selfNotified->fetchColumn() === 0,
        'a broadcast reaches every other active user but not the admin sending it');

    // ----- Admin access rules -------------------------------------------
    // A plain member must not reach an admin route, an admin action needs the
    // session token, and the account guards hold.
    $guardEmail = 'regression-admin-' . bin2hex(random_bytes(4)) . '@example.com';
    $pdo->prepare('INSERT INTO users (name, email, password, email_verified_at) VALUES (?, ?, ?, NOW())')
        ->execute(['__regression_member', $guardEmail, password_hash($tempPassword, PASSWORD_DEFAULT)]);
    $guardId = (int)$pdo->lastInsertId();
    $fixUserIds[] = $guardId;
    $memberJar = tempnam(sys_get_temp_dir(), 'koodbook-member-');
    $memberLoginToken = t_csrf(t_request($baseUrl . '/login.php', [], $memberJar)['body']);
    $memberLogin = t_request($baseUrl . '/login.php', ['post' => [
        'csrf_token' => $memberLoginToken,
        'email' => $guardEmail,
        'password' => $tempPassword,
    ]], $memberJar);
    t_assert($memberLogin['status'] === 302, 'the plain member used by the admin checks can log in');
    // Walk the folder, so a new admin route is covered as soon as it exists.
    // An id in the query is ignored by the routes that do not read one.
    $adminFiles = glob(__DIR__ . '/../admin/*.php') ?: [];
    sort($adminFiles);
    $adminRoutes = array_map(static fn(string $path): string => 'admin/' . basename($path), $adminFiles);
    t_assert(count($adminRoutes) >= 14, 'the admin folder still holds its route files');
    $reached = [];
    foreach ($adminRoutes as $adminRoute) {
        $answer = t_request($baseUrl . '/' . $adminRoute . '?id=1', [], $memberJar);
        if ($answer['status'] !== 403) $reached[] = $adminRoute . ' (' . $answer['status'] . ')';
    }
    if ($reached) echo '  reached: ' . implode(', ', $reached) . "\n";
    t_assert($reached === [], 'a plain member gets 403 on every admin route');

    // Every route file keeps its role check, and every route that handles a
    // POST keeps its token check.
    $unguarded = [];
    foreach ($adminFiles as $adminFile) {
        $source = (string)file_get_contents($adminFile);
        if (!str_contains($source, 'require_admin()')) $unguarded[] = basename($adminFile) . ' has no role check';
        if (str_contains($source, "REQUEST_METHOD']") && !str_contains($source, 'verify_csrf()')) {
            $unguarded[] = basename($adminFile) . ' has no token check';
        }
    }
    if ($unguarded) echo '  unguarded: ' . implode(', ', $unguarded) . "\n";
    t_assert($unguarded === [], 'every admin route keeps its role check and every POST its token check');

    // The account is read from the database on each request, so make sure this
    // session still belongs to an active admin.
    $pdo->prepare("UPDATE users SET role = 'admin', status = 'active' WHERE id = ?")->execute([$tempUserId]);
    $adminUsersPage = t_request($baseUrl . '/admin/users.php', [], $tmpCookie);
    $adminUsersToken = t_csrf($adminUsersPage['body']);
    $noToken = t_request($baseUrl . '/admin/users.php', ['post' => [
        'user_id' => $guardId,
        'action' => 'suspend',
    ]], $tmpCookie);
    t_assert($noToken['status'] === 403, 'an admin action without the CSRF token is refused');

    $selfSuspend = t_request($baseUrl . '/admin/users.php', ['post' => [
        'csrf_token' => $adminUsersToken,
        'user_id' => $tempUserId,
        'action' => 'suspend',
    ]], $tmpCookie);
    $selfState = $pdo->prepare('SELECT status FROM users WHERE id = ?');
    $selfState->execute([$tempUserId]);
    t_assert($selfSuspend['status'] === 302 && $selfState->fetchColumn() === 'active',
        'an admin cannot suspend their own account from the user list');

    // A password reset ends the sessions that were open before it, or a stolen
    // cookie would keep working after the password changed.
    $memberBefore = t_request($baseUrl . '/admin/index.php', [], $memberJar);
    $versionBefore = (int)$pdo->query('SELECT session_version FROM users WHERE id = ' . $guardId)->fetchColumn();
    $adminUserPage = t_request($baseUrl . '/admin/user.php?id=' . $guardId, [], $tmpCookie);
    $guardReset = t_request($baseUrl . '/admin/user.php?id=' . $guardId, ['post' => [
        'csrf_token' => t_csrf($adminUserPage['body']),
        'user_id' => $guardId,
        'action' => 'reset_password',
        'new_password' => 'Rotated123!',
    ]], $tmpCookie);
    $memberAfter = t_request($baseUrl . '/admin/index.php', [], $memberJar);
    $guardRowStmt = $pdo->prepare('SELECT password, session_version FROM users WHERE id = ?');
    $guardRowStmt->execute([$guardId]);
    $guardRow = $guardRowStmt->fetch() ?: [];
    t_assert($memberBefore['status'] === 403, 'the member session works before the password reset');
    t_assert($guardReset['status'] === 302
        && password_verify('Rotated123!', (string)($guardRow['password'] ?? ''))
        && (int)($guardRow['session_version'] ?? 0) > $versionBefore
        && $memberAfter['status'] === 302
        && str_contains($memberAfter['headers'], 'login.php'),
        'a password reset stores the new password and signs out the other sessions');

    // The account page guards. A self-delete or self-demote would remove the
    // admin's own access, so both are refused.
    $adminSelfPage = t_request($baseUrl . '/admin/user.php?id=' . $tempUserId, [], $tmpCookie);
    $adminSelfToken = t_csrf($adminSelfPage['body']);
    $selfDelete = t_request($baseUrl . '/admin/user.php?id=' . $tempUserId, ['post' => [
        'csrf_token' => $adminSelfToken,
        'user_id' => $tempUserId,
        'action' => 'delete',
    ]], $tmpCookie);
    $selfDeletePage = t_request($baseUrl . '/admin/user.php?id=' . $tempUserId, [], $tmpCookie);
    t_assert($selfDelete['status'] === 302
        && $selfDeletePage['status'] === 200
        && str_contains($selfDeletePage['body'], 'You cannot delete your own account.'),
        'an admin cannot delete their own account');

    $selfDemote = t_request($baseUrl . '/admin/user.php?id=' . $tempUserId, ['post' => [
        'csrf_token' => $adminSelfToken,
        'user_id' => $tempUserId,
        'action' => 'demote',
    ]], $tmpCookie);
    $selfRoleStmt = $pdo->prepare('SELECT role FROM users WHERE id = ?');
    $selfRoleStmt->execute([$tempUserId]);
    $selfRole = $selfRoleStmt->fetchColumn();
    $selfDemotePage = t_request($baseUrl . '/admin/user.php?id=' . $tempUserId, [], $tmpCookie);
    t_assert($selfDemote['status'] === 302
        && $selfRole === 'admin'
        && str_contains($selfDemotePage['body'], 'You cannot demote yourself.'),
        'an admin cannot demote themselves');

    // The "last active admin" rule counts every active admin in the database,
    // and the admin sending the request always counts, so the rule cannot fire
    // on this shared database without suspending the real admin accounts. Test
    // the property it protects instead: a refused delete leaves access intact.
    $adminsLeft = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")->fetchColumn();
    t_assert($adminsLeft >= 1 && $selfRole === 'admin',
        'at least one active admin remains after the refused delete and demote');
    @unlink($memberJar);

    // ----- Room invite search -------------------------------------------
    // The invite search form is a GET search, so it must sit outside the
    // message composer form; nested forms made its submit post an empty message.
    $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content) VALUES (?, 'project', ?, ?)")
        ->execute([$tempUserId, 'Room invite regression', 'Project used by the room invite search test.']);
    $roomPostId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO conversations (project_id) VALUES (?)')->execute([$roomPostId]);
    $roomConversationId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?)')
        ->execute([$roomConversationId, $tempUserId]);
    $roomPage = t_request($baseUrl . '/room.php?id=' . $roomPostId, [], $tmpCookie);
    $composerAt = strpos($roomPage['body'], 'data-room-form');
    $composerEnd = $composerAt === false ? false : strpos($roomPage['body'], '</form>', $composerAt);
    $inviteAt = strpos($roomPage['body'], 'room-invite-search');
    t_assert($composerEnd !== false && $inviteAt !== false && $composerEnd < $inviteAt,
        'the room invite search form sits outside the message composer form');
    t_assert(str_contains($roomPage['body'], 'id="room-invite"') && str_contains($roomPage['body'], '#room-invite"'),
        'the invite search returns to the invite panel instead of the top of the page');
    // The group video call: a start button and a tile grid for the members.
    t_assert(str_contains($roomPage['body'], 'data-room-call-start')
        && str_contains($roomPage['body'], 'data-room-call-grid')
        && str_contains($roomPage['body'], 'data-room-call-close')
        && str_contains($roomPage['body'], 'assets/room-call.js'),
        'a room member sees the group video call button, its panel and a close button');
    t_assert(str_contains($roomPage['body'], 'data-room-call-people-list')
        && str_contains($roomPage['body'], 'data-room-call-toasts')
        && str_contains($roomPage['body'], 'data-room-call-grid data-count="1"'),
        'the call panel has a tile grid, a member list and room for join notices');
    t_assert(str_contains($roomPage['body'], '"iceServers"') && str_contains($roomPage['body'], '"callLimit"'),
        'the room page hands the call its ICE servers and member limit');
    // A finished group call leaves one short entry in the room thread.
    $callEntry = record_group_call_log($pdo, $roomConversationId, $tempUserId, [
        'media' => 'video', 'status' => 'answered', 'seconds' => 125, 'people' => 3,
    ]);
    $callEntryData = $callEntry ? call_log_data((string)$callEntry['body']) : null;
    t_assert($callEntryData !== null && (int)$callEntryData['people'] === 3 && (int)$callEntryData['seconds'] === 125,
        'a finished group call is stored as one call entry with its head count');
    [$callTitle, $callDetail] = $callEntryData ? call_log_text($callEntryData, false) : ['', ''];
    t_assert($callTitle === 'Group video call' && str_contains($callDetail, '3 people') && str_contains($callDetail, '2:05'),
        'the group call entry names the call, its length and its people');
    t_assert(str_contains(call_log_snippet($callEntryData ?? []), 'Group video call'),
        'the inbox preview names a group call');
    $callHtml = call_log_html($callEntryData ?? [], false);
    t_assert(str_contains($callHtml, 'data-call-group="3"') && !str_contains($callHtml, 'data-call-back'),
        'a group call entry has no call-back button');
    $roomWithCall = t_request($baseUrl . '/room.php?id=' . $roomPostId, [], $tmpCookie);
    t_assert(str_contains($roomWithCall['body'], 'data-call-group="3"')
        && !str_contains($roomWithCall['body'], '[[koodbook-call]]'),
        'the room thread shows the call entry instead of its marker text');
    $roomsPage = t_request($baseUrl . '/rooms.php', [], $tmpCookie);
    t_assert($roomsPage['status'] === 200
        && str_contains($roomsPage['body'], 'Room invite regression')
        && str_contains($roomsPage['body'], 'room.php?id=' . $roomPostId),
        'the rooms page lists the team rooms the viewer belongs to');
    $unreadRooms = t_request($baseUrl . '/rooms.php?filter=unread', [], $tmpCookie);
    $myRooms = t_request($baseUrl . '/rooms.php?filter=mine', [], $tmpCookie);
    t_assert(preg_match('/class="back-link" href="[^"]*\/index\.php"/', $roomsPage['body']) === 1
        && str_contains($roomsPage['body'], '<span>Feed</span>')
        && str_contains($roomsPage['body'], 'rooms.php?filter=unread') && str_contains($roomsPage['body'], 'rooms.php?filter=mine'),
        'team rooms link back to the feed and offer unread and owned filters');
    t_assert($unreadRooms['status'] === 200 && str_contains($unreadRooms['body'], 'No rooms match this filter')
        && $myRooms['status'] === 200 && str_contains($myRooms['body'], 'room.php?id=' . $roomPostId),
        'the unread and owned filters narrow the room list');
    $feedSource = (string) file_get_contents(__DIR__ . '/../index.php');
    t_assert(str_contains($roomsPage['body'], 'room' . 's.php"') && str_contains($feedSource, "url('rooms.php')"),
        'the sidebar and account menu link to the rooms page');
    $menuScript = (string) file_get_contents(__DIR__ . '/../assets/message-actions.js');
    $menuStyles = (string) file_get_contents(__DIR__ . '/../assets/style.css');
    t_assert(str_contains($menuScript, "classList.add('is-below')") && str_contains($menuStyles, '.message-actions-menu.is-below'),
        'the message options menu flips below the action row when there is no room above');
    t_assert(str_contains($menuScript, 'const toggleRect = toggle.getBoundingClientRect();')
        && !str_contains($menuScript, 'bubbleRect')
        && !str_contains($menuStyles, '.message-actions-menu.is-side'),
        'the options menu opens next to its trigger for every message, photos included');
    $appSource = (string) file_get_contents(__DIR__ . '/../assets/app.js');
    t_assert(str_contains($appSource, 'A click outside an open menu only dismisses it')
        && str_contains($appSource, "if (!event.target.closest('a, button, [role=\"button\"]')) return;"),
        'an outside click that closes a card menu does not also activate the card');

    // ----- Comment filters on project and snippet pages ------------------
    $projectSorted = t_request($baseUrl . '/project.php?id=' . $roomPostId . '&comments=all', [], $tmpCookie);
    t_assert($projectSorted['status'] === 200 && str_contains($projectSorted['body'], 'comment-filters')
        && str_contains($projectSorted['body'], 'comments=all#comments')
        && str_contains($projectSorted['body'], 'aria-current="page"')
        && str_contains($projectSorted['body'], 'name="context" value="project"')
        && str_contains($projectSorted['body'], 'name="comment_sort" value="all"'),
        'project comments render the shared sort filters and keep the sort in the form');
    $projectComment = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => t_csrf($projectSorted['body']),
        'post_id' => $roomPostId,
        'context' => 'project',
        'return_page' => 1,
        'comment_sort' => 'all',
        'comment' => 'Project sort regression comment.',
    ]], $tmpCookie);
    t_assert($projectComment['status'] === 302 && str_contains($projectComment['headers'], 'project.php?id=' . $roomPostId)
        && str_contains($projectComment['headers'], 'comments=all'),
        'a project comment returns to the project page with its sort');

    $pdo->prepare("INSERT INTO posts (user_id, post_type, title, content, programming_language, code_content)
        VALUES (?, 'snippet', ?, ?, 'PHP', 'echo 1;')")
        ->execute([$tempUserId, 'Snippet sort regression', 'Snippet used by the comment sort test.']);
    $snippetFilterPostId = (int)$pdo->lastInsertId();
    $snippetSorted = t_request($baseUrl . '/snippet.php?id=' . $snippetFilterPostId . '&comments=relevant', [], $tmpCookie);
    t_assert($snippetSorted['status'] === 200 && str_contains($snippetSorted['body'], 'comment-filters')
        && str_contains($snippetSorted['body'], 'comments=relevant#comments')
        && str_contains($snippetSorted['body'], 'aria-current="page"')
        && str_contains($snippetSorted['body'], 'name="context" value="snippet"')
        && str_contains($snippetSorted['body'], 'name="comment_sort" value="relevant"'),
        'snippet comments render the shared sort filters and keep the sort in the form');
    $snippetComment = t_request($baseUrl . '/add_comment.php', ['post' => [
        'csrf_token' => t_csrf($snippetSorted['body']),
        'post_id' => $snippetFilterPostId,
        'context' => 'snippet',
        'return_page' => 1,
        'comment_sort' => 'relevant',
        'comment' => 'Snippet sort regression comment.',
    ]], $tmpCookie);
    t_assert($snippetComment['status'] === 302 && str_contains($snippetComment['headers'], 'snippet.php?id=' . $snippetFilterPostId)
        && str_contains($snippetComment['headers'], 'comments=relevant'),
        'a snippet comment returns to the snippet page with its sort');

    // ----- Correcting a mistyped signup address ---------------------------
    // The address correction reuses the email-change flow, so the new address
    // gets its own link and the old address's link stops working.
    $pdo->prepare('UPDATE users SET email_verified_at = NULL WHERE id = ?')->execute([$tempUserId]);
    $fixedEmail = 'regression-fixed-' . bin2hex(random_bytes(4)) . '@example.com';
    t_assert(issue_email_verification($pdo, $tempUserId), 'a verification email is issued for the mistyped address');
    $oldAddressToken = t_last_mail_token(mail_log_path(), 'verify_email.php');
    t_assert(issue_email_change($pdo, $tempUserId, $fixedEmail), 'correcting the address sends a link to the new one');
    t_assert($oldAddressToken !== '' && !verify_email_with_token($pdo, $oldAddressToken), 'the mistyped address link stops working after a correction');
    $changeToken = t_last_mail_token(mail_log_path(), 'verify_email_change.php');
    t_assert($changeToken !== '' && verify_email_change_with_token($pdo, $changeToken), 'the corrected address is confirmed');
    $fixedStmt = $pdo->prepare('SELECT email, email_verified_at FROM users WHERE id = ?');
    $fixedStmt->execute([$tempUserId]);
    $fixedRow = $fixedStmt->fetch();
    t_assert(($fixedRow['email'] ?? '') === $fixedEmail, 'the corrected address replaces the mistyped one');
    t_assert(!empty($fixedRow['email_verified_at']), 'confirming the corrected address unlocks the account');
    $pdo->prepare('DELETE FROM email_change_tokens WHERE user_id = ?')->execute([$tempUserId]);
} catch (Throwable $e) {
    t_assert(false, 'test run completed without exception: ' . $e->getMessage());
} finally {
    try {
        // Fixture rows are removed explicitly as well as by the foreign-key
        // cascade, so a run leaves the same state on any table order.
        $fixtureIds = array_values(array_filter(array_merge([$tempUserId], $fixUserIds)));
        if ($fixtureIds) {
            $fixtureIn = implode(',', array_map('intval', $fixtureIds));
            foreach (['likes', 'post_bookmarks', 'comment_likes', 'user_skills', 'tag_follows',
                'ws_tokens', 'answer_votes', 'message_reactions', 'user_pinned_posts'] as $fixtureTable) {
                $pdo->exec("DELETE FROM {$fixtureTable} WHERE user_id IN ({$fixtureIn})");
            }
            $pdo->exec("DELETE FROM follows WHERE follower_id IN ({$fixtureIn}) OR followed_id IN ({$fixtureIn})");
        }
        if ($removalId > 0) {
            $pdo->prepare('DELETE FROM moderation_removals WHERE id = ?')->execute([$removalId]);
        }
        if ($seoQuestionId > 0) {
            $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$seoQuestionId]);
        }
        if ($imageFixture !== '') {
            foreach (glob(upload_absolute_path(preg_replace('/\.png$/', '', $imageFixture)) . '*') ?: [] as $imageFile) @unlink($imageFile);
        }
        if ($backfillFolder !== '') {
            foreach (glob(upload_absolute_path($backfillFolder) . '/*') ?: [] as $imageFile) @unlink($imageFile);
            @rmdir(upload_absolute_path($backfillFolder));
        }
        if ($fixUserIds) {
            $pdo->prepare('DELETE FROM users WHERE id IN (' . implode(',', array_map('intval', $fixUserIds)) . ')')->execute();
        }
        if ($capTagSlug !== '') {
            $pdo->prepare('DELETE FROM tags WHERE slug IN (?, ?)')->execute([$capTagSlug, $capTagSlug . '-topic']);
        }
        if ($regressionGroupId > 0) {
            $pdo->prepare('DELETE FROM message_attachments WHERE message_id IN (SELECT id FROM messages WHERE conversation_id = ?)')->execute([$regressionGroupId]);
            $pdo->prepare('DELETE FROM messages WHERE conversation_id = ?')->execute([$regressionGroupId]);
            $pdo->prepare('DELETE FROM conversation_participants WHERE conversation_id = ?')->execute([$regressionGroupId]);
            $pdo->prepare('DELETE FROM conversations WHERE id = ?')->execute([$regressionGroupId]);
        }
        if ($snippetFilterPostId > 0) {
            $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$snippetFilterPostId]);
        }
        $pdo->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([$tempUserId]);
        $pdo->prepare('DELETE FROM email_change_tokens WHERE user_id = ?')->execute([$tempUserId]);
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$tempUserId]);
        if ($collapsePostId > 0) {
            $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$collapsePostId]);
        }
        if ($removalPostId > 0) {
            $pdo->prepare('DELETE FROM comments WHERE post_id = ?')->execute([$removalPostId]);
            $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$removalPostId]);
        }
        if ($postId > 0) {
            $pdo->prepare('DELETE FROM notifications WHERE post_id = ?')->execute([$postId]);
            $pdo->prepare('DELETE FROM comments WHERE post_id = ?')->execute([$postId]);
            $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
        }
        if ($tempUserId > 0) {
            $pdo->prepare('DELETE FROM notification_emails WHERE recipient_id = ?')->execute([$tempUserId]);
            $pdo->prepare('DELETE FROM notifications WHERE actor_id = ? OR recipient_id = ?')->execute([$tempUserId, $tempUserId]);
            $pdo->prepare('DELETE FROM comments WHERE user_id = ?')->execute([$tempUserId]);
            $pdo->prepare('DELETE FROM likes WHERE user_id = ?')->execute([$tempUserId]);
            $pdo->prepare('DELETE FROM post_tags WHERE post_id IN (SELECT id FROM posts WHERE user_id = ?)')->execute([$tempUserId]);
            $pdo->prepare('DELETE FROM posts WHERE user_id = ?')->execute([$tempUserId]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$tempUserId]);
        }
    } catch (Throwable $cleanupError) {
        echo 'CLEANUP ERROR: ' . $cleanupError->getMessage() . "\n";
    }
    if ($tmpCookie) @unlink($tmpCookie);
}

// ----- Isolation: the suite must leave the database as it found it ---------
try {
    $residue = (int)$pdo->query("SELECT
        (SELECT COUNT(*) FROM posts WHERE title LIKE '__regression%') +
        (SELECT COUNT(*) FROM comments WHERE comment LIKE '__regression%') +
        (SELECT COUNT(*) FROM users WHERE email LIKE '__regression%' OR name LIKE '__regression%')")->fetchColumn();
    t_assert($residue === 0, 'the suite leaves no fixture rows in the database');
} catch (Throwable $e) {
    t_assert(false, 'the suite leaves no fixture rows in the database');
}

if (DB_NAME === 'socialhub') {
    echo "\nNote: checks ran against the development database '" . DB_NAME . "' (fixtures are removed afterwards).\n"
        . "For a scratch database, set KOODBOOK_DB_NAME and point KOODBOOK_TEST_URL at a copy of the site.\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
