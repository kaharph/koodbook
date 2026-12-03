<?php
$user = current_user();
$pageTitle = $pageTitle ?? 'Home';
$pageDescription = $pageDescription ?? 'Koodbook is a developer community for sharing knowledge, asking questions, exchanging code snippets, and showcasing projects.';
$pageDescription = mb_strimwidth(trim(strip_tags((string)$pageDescription)), 0, 300, '…');
$canonicalUrl = $canonicalUrl ?? current_absolute_url();
$ogType = $ogType ?? 'website';
$ogImage = $ogImage ?? '';
$ogImage = $ogImage !== '' ? absolute_url($ogImage) : '';
$robots = $robots ?? 'index, follow';
$jsonLd = $jsonLd ?? null;
$unreadCount = $user ? unread_notification_count($pdo, (int)$user['id']) : 0;
$unreadMessages = $user ? unread_message_count($pdo, (int)$user['id']) : 0;
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$isChatPage = in_array($currentPage, ['messages.php', 'room.php'], true);
// The feed has the inline composer; everywhere else the header offers the dialog.
$showComposerButton = $user && $currentPage !== 'index.php'
    && !str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/admin/');
$navMain = [
    'index.php' => ['label' => 'Home', 'icon' => 'home'],
    'questions.php' => ['label' => 'Questions', 'icon' => 'question'],
    'snippets.php' => ['label' => 'Snippets', 'icon' => 'code'],
    'projects.php' => ['label' => 'Projects', 'icon' => 'project'],
    'developers.php' => ['label' => 'Developers', 'icon' => 'users'],
];
$navPersonal = [
    'messages.php' => ['label' => 'Messages', 'icon' => 'inbox'],
    'bookmarks.php' => ['label' => 'Bookmarks', 'icon' => 'bookmark'],
    'notifications.php' => ['label' => 'Notifications', 'icon' => 'bell'],
    'settings.php' => ['label' => 'Settings', 'icon' => 'settings'],
];
$searchValue = trim((string)($_GET['q'] ?? ''));
$needsEmailVerification = $user && empty($user['email_verified_at'])
    && !in_array($currentPage, ['verify_email.php', 'resend_verification.php', 'verify_required.php'], true);
// Signed-in users follow the light/dark theme saved on their account; guests use
// this browser's choice. The neobrutalist skin is a separate signed-in preference.
$accountTheme = $user ? (($user['theme'] ?? 'light') === 'dark' ? 'dark' : 'light') : null;
?>
<!doctype html>
<html lang="en"<?= $accountTheme === 'dark' ? ' data-theme="dark"' : '' ?><?= $accountTheme !== null ? ' data-theme-account' : '' ?>>
<head>
    <?php $themeInitFile = __DIR__ . '/../assets/theme-init.js'; ?>
    <script src="<?= e(url('assets/theme-init.js')) ?>?v=<?= e(is_file($themeInitFile) ? (string)filemtime($themeInitFile) : '1') ?>"></script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
    <meta name="description" content="<?= e($pageDescription) ?>">
    <link rel="canonical" href="<?= e($canonicalUrl) ?>">
    <meta name="robots" content="<?= e($robots) ?>">
    <meta property="og:site_name" content="<?= e(APP_NAME) ?>">
    <meta property="og:type" content="<?= e($ogType) ?>">
    <meta property="og:title" content="<?= e($pageTitle) ?> · <?= e(APP_NAME) ?>">
    <meta property="og:description" content="<?= e($pageDescription) ?>">
    <meta property="og:url" content="<?= e($canonicalUrl) ?>">
    <?php if ($ogImage !== ''): ?><meta property="og:image" content="<?= e($ogImage) ?>"><?php endif; ?>
    <meta name="twitter:card" content="<?= $ogImage !== '' ? 'summary_large_image' : 'summary' ?>">
    <meta name="twitter:title" content="<?= e($pageTitle) ?> · <?= e(APP_NAME) ?>">
    <meta name="twitter:description" content="<?= e($pageDescription) ?>">
    <?php if ($ogImage !== ''): ?><meta name="twitter:image" content="<?= e($ogImage) ?>" alt="<?= e($pageTitle) ?>"><?php endif; ?>
    <link rel="sitemap" type="application/xml" href="<?= e(url('sitemap.php')) ?>">
    <?php if ($jsonLd): ?><script type="application/ld+json"><?= json_encode($jsonLd, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script><?php endif; ?>
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="theme-endpoint" content="<?= e(url('set_theme.php')) ?>">
<?php
$styleFile = __DIR__ . '/../assets/style.css';
$styleVersion = is_file($styleFile) ? (string) filemtime($styleFile) : '1';
$brutalStyleFile = __DIR__ . '/../assets/brutal.css';
$brutalStyleVersion = is_file($brutalStyleFile) ? (string) filemtime($brutalStyleFile) : '1';
$hljsStyleFile = __DIR__ . '/../assets/vendor/highlight.css';
$hljsStyleVersion = is_file($hljsStyleFile) ? (string) filemtime($hljsStyleFile) : '1';
?>
    <link rel="stylesheet" href="<?= e(url('assets/vendor/highlight.css')) ?>?v=<?= e($hljsStyleVersion) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/style.css')) ?>?v=<?= e($styleVersion) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/brutal.css')) ?>?v=<?= e($brutalStyleVersion) ?>">
    <link rel="icon" href="data:image/svg+xml,<?= rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="7" fill="#174D3A"/><text x="16" y="22" font-family="monospace" font-size="18" font-weight="bold" fill="#D8E86A" text-anchor="middle">K</text></svg>') ?>">
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
<header class="topbar">
    <div class="topbar-inner">
        <button class="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" title="Open navigation" data-menu-toggle><?= icon('menu') ?></button>
        <a class="brand" href="<?= e(url('index.php')) ?>" aria-label="Koodbook home">
            <span class="brand-mark" aria-hidden="true">K</span>
            <span class="brand-name">kood<span>book</span></span>
        </a>
        <form class="top-search" action="<?= e(url('search.php')) ?>" method="get" role="search">
            <input type="search" name="q" placeholder="Search posts, questions, snippets, developers…" value="<?= e($searchValue) ?>" aria-label="Search">
            <button class="top-search-submit" type="submit" aria-label="Search" title="Search"><?= icon('search') ?></button>
        </form>
        <nav class="top-nav" aria-label="Primary">
            <button class="top-nav-link theme-toggle" type="button" data-theme-toggle aria-pressed="false" aria-label="Switch to dark theme" title="Switch to dark theme">
                <?= icon('moon', 'icon-moon') ?><?= icon('sun', 'icon-sun') ?>
            </button>
            <?php if ($user): ?>
                <?php if ($showComposerButton): ?>
                    <button class="compose-open" type="button" data-compose-open aria-label="New post" title="New post"><?= icon('plus') ?><span class="compose-label">Post</span></button>
                <?php endif; ?>
                <a class="top-nav-link <?= $currentPage === 'messages.php' ? 'active' : '' ?>" href="<?= e(url('messages.php')) ?>" aria-label="Messages<?= $unreadMessages ? ' (' . ($unreadMessages > 9 ? '9+' : $unreadMessages) . ' unread)' : '' ?>" title="Messages" data-message-link><?= icon('inbox') ?><?php if ($unreadMessages): ?><span class="nav-count" data-message-badge><?= $unreadMessages > 9 ? '9+' : $unreadMessages ?></span><?php endif; ?></a>
                <a class="top-nav-link <?= $currentPage === 'notifications.php' ? 'active' : '' ?>" href="<?= e(url('notifications.php')) ?>" aria-label="Notifications" title="Notifications" data-notification-link data-notification-url="<?= e(url('notifications_unread.php')) ?>" data-notification-label="Notifications"><?= icon('bell') ?><span class="nav-count" data-notification-badge<?= $unreadCount ? '' : ' hidden' ?>><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span></a>
                <div class="card-menu user-menu" data-card-menu>
                    <button class="user-menu-trigger" type="button" data-card-menu-trigger aria-haspopup="true" aria-expanded="false" aria-label="Account menu" title="Account menu">
                        <?= avatar_html($user['profile_picture'], $user['name'], 'avatar avatar-small') ?>
                    </button>
                    <div class="card-menu-panel user-menu-panel" hidden data-card-menu-panel>
                        <div class="user-menu-head">
                            <strong><?= user_name($user['name'], $user['role'] ?? null) ?></strong>
                            <?php if (!empty($user['email'])): ?><small><?= e($user['email']) ?></small><?php endif; ?>
                        </div>
                        <a class="card-menu-item" href="<?= e(url('profile.php?id=' . $user['id'])) ?>"><?= icon('user') ?> My profile</a>
                        <a class="card-menu-item" href="<?= e(url('messages.php')) ?>"><?= icon('inbox') ?> Messages<?php if ($unreadMessages): ?><span class="user-menu-count"><?= $unreadMessages > 9 ? '9+' : $unreadMessages ?></span><?php endif; ?></a>
                        <a class="card-menu-item" href="<?= e(url('notifications.php')) ?>"><?= icon('bell') ?> Notifications<?php if ($unreadCount): ?><span class="user-menu-count"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span><?php endif; ?></a>
                        <a class="card-menu-item" href="<?= e(url('rooms.php')) ?>"><?= icon('users') ?> Team rooms</a>
                        <a class="card-menu-item" href="<?= e(url('bookmarks.php')) ?>"><?= icon('bookmark') ?> Bookmarks</a>
                        <a class="card-menu-item" href="<?= e(url('settings.php')) ?>"><?= icon('settings') ?> Settings</a>
                        <button class="card-menu-item user-menu-skin" type="button" data-skin-toggle role="switch" aria-checked="false" title="Turn the neobrutalist skin on or off">
                            <?= icon('image') ?><span>Neobrutalist skin</span>
                            <span class="skin-toggle-state" data-skin-state>Off</span>
                            <span class="skin-switch" aria-hidden="true"></span>
                        </button>
                        <?php if (($user['role'] ?? 'user') === 'admin'): ?>
                            <a class="card-menu-item" href="<?= e(url('admin/index.php')) ?>"><?= icon('flag') ?> Admin panel</a>
                        <?php endif; ?>
                        <div class="card-menu-divider"></div>
                        <form action="<?= e(url('logout.php')) ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <button class="card-menu-item card-menu-danger" type="submit"><?= icon('logout') ?> Log out</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <a href="<?= e(url('login.php')) ?>">Log in</a>
                <a class="nav-cta" href="<?= e(url('register.php')) ?>" aria-label="Join Koodbook"><span class="nav-cta-full">Join Koodbook</span><span class="nav-cta-short" aria-hidden="true">Join</span></a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<div class="mobile-nav" data-mobile-nav hidden>
    <form class="mobile-search" action="<?= e(url('search.php')) ?>" method="get" role="search">
        <input type="search" name="q" placeholder="Search Koodbook…" aria-label="Search">
        <button type="submit" aria-label="Search" title="Search"><?= icon('search') ?></button>
    </form>
    <nav aria-label="Mobile">
        <?php foreach ($navMain as $file => $item): ?>
            <a class="mobile-nav-link <?= $currentPage === $file ? 'active' : '' ?>" href="<?= e(url($file)) ?>"><?= icon($item['icon']) ?><span><?= e($item['label']) ?></span></a>
        <?php endforeach; ?>
        <?php if ($user): ?>
            <div class="mobile-nav-divider"></div>
            <?php foreach ($navPersonal as $file => $item): ?>
                <a class="mobile-nav-link <?= $currentPage === $file ? 'active' : '' ?>" href="<?= e(url($file)) ?>"><?= icon($item['icon']) ?><span><?= e($item['label']) ?></span></a>
            <?php endforeach; ?>
            <a class="mobile-nav-link" href="<?= e(url('profile.php?id=' . $user['id'])) ?>"><?= icon('user') ?><span>My Profile</span></a>
        <?php else: ?>
            <div class="mobile-nav-divider"></div>
            <a class="mobile-nav-link" href="<?= e(url('login.php')) ?>"><?= icon('logout') ?><span>Log in</span></a>
        <?php endif; ?>
    </nav>
</div>

<main class="container" id="main">
<?php show_flash(); ?>
<?php if ($needsEmailVerification): ?>
<div class="alert alert-verify" role="status">
    <span>Please confirm your email address. Check your inbox for the verification link.</span>
    <form method="post" action="<?= e(url('resend_verification.php')) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <button class="alert-verify-button" type="submit">Resend email</button>
    </form>
</div>
<?php endif; ?>
<?php if ($user && !$isChatPage): ?>
<script type="application/json" id="message-badge-config"><?= json_encode([
    'userId' => (int)$user['id'],
    'count' => $unreadMessages,
    'wsUrl' => ws_url(),
    'token' => ws_token_for_user($pdo, (int)$user['id']),
    'tokenUrl' => url('ws_token.php'),
    'unreadUrl' => url('messages_unread.php'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/message-badge.js')) ?>?v=<?= e(is_file(__DIR__ . '/../assets/message-badge.js') ? (string)filemtime(__DIR__ . '/../assets/message-badge.js') : '1') ?>" defer></script>
<?php endif; ?>
