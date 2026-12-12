<?php
/**
 * Phone tab bar: Home, Explore, Create, Saved, Profile.
 *
 * The bar is a phone-only element (hidden above 640px in assets/style.css).
 * Pages whose own controls sit at the bottom of the screen (chat, the admin
 * area, the auth screens) leave it out, so nothing covers their input.
 */
$mobileNavUser = $user ?? current_user();
$mobileNavPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));

$mobileNavHidden = [
    'login.php', 'register.php', 'forgot_password.php', 'reset_password.php',
    'verify_email.php', 'verify_email_change.php', 'verify_required.php',
    'resend_verification.php', 'messages.php', 'room.php', 'call.php',
    'unsubscribe.php',
];

if (!in_array($mobileNavPage, $mobileNavHidden, true)
    && !str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/')) {
    $profileHref = $mobileNavUser ? url('profile.php?id=' . (int)$mobileNavUser['id']) : url('login.php');
    $createHref = $mobileNavUser ? url('create_post.php') : url('login.php');
    $savedHref = $mobileNavUser ? url('bookmarks.php') : url('login.php');

    $mobileNavItems = [
        ['label' => 'Home', 'icon' => 'home', 'href' => url('index.php'), 'active' => ['index.php', 'post.php', 'project.php', 'snippet.php', 'question.php']],
        ['label' => 'Explore', 'icon' => 'globe', 'href' => url('questions.php'), 'active' => ['questions.php', 'questions', 'developers.php', 'projects.php', 'snippets.php', 'search.php']],
        ['label' => 'Create', 'icon' => 'plus', 'href' => $createHref, 'active' => ['create_post.php', 'ask.php', 'create_snippet.php', 'create_project.php'], 'primary' => true],
        ['label' => 'Saved', 'icon' => 'bookmark', 'href' => $savedHref, 'active' => ['bookmarks.php']],
        ['label' => 'Profile', 'icon' => 'user', 'href' => $profileHref, 'active' => ['profile.php', 'edit_profile.php', 'settings.php', 'onboarding.php']],
    ];
    ?>
    <nav class="tabbar" aria-label="Phone navigation">
        <?php foreach ($mobileNavItems as $item): ?>
            <a class="tabbar-item<?= !empty($item['primary']) ? ' tabbar-create' : '' ?><?= in_array($mobileNavPage, $item['active'], true) ? ' active' : '' ?>"
               href="<?= e($item['href']) ?>"<?= in_array($mobileNavPage, $item['active'], true) ? ' aria-current="page"' : '' ?>>
                <span class="tabbar-icon"><?= icon($item['icon']) ?></span>
                <span class="tabbar-label"><?= e($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}
