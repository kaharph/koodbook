<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

header('Content-Type: application/xml; charset=utf-8');
$xmlEscape = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$urls = [];
foreach (['index.php', 'questions.php', 'snippets.php', 'projects.php', 'developers.php'] as $path) {
    $urls[] = ['loc' => absolute_url($path), 'lastmod' => null];
}

$stmt = $pdo->query("SELECT id, post_type, created_at FROM posts WHERE visibility = 'public' ORDER BY created_at DESC LIMIT 5000");
foreach ($stmt->fetchAll() as $post) {
    $file = match ($post['post_type']) {
        'question' => 'question.php',
        'snippet' => 'snippet.php',
        'project' => 'project.php',
        default => 'post.php',
    };
    $urls[] = [
        'loc' => absolute_url($file . '?id=' . (int)$post['id']),
        'lastmod' => date('c', strtotime($post['created_at'])),
    ];
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $entry) {
    echo '  <url><loc>' . $xmlEscape($entry['loc']) . '</loc>';
    if ($entry['lastmod']) echo '<lastmod>' . $xmlEscape($entry['lastmod']) . '</lastmod>';
    echo "</url>\n";
}
echo '</urlset>';
