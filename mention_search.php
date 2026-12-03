<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// Suggestions for the @mention autocomplete. Picking a name only inserts text:
// mention_map()/mention_pattern() still decide on save what counts as a mention.
header('Cache-Control: no-store, private');
$viewer = current_user();
if (!$viewer) {
    json_response(['error' => 'Log in to search people.'], 401);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['error' => 'Method not allowed.'], 405);
}

$q = trim(mb_substr(trim((string)($_GET['q'] ?? '')), 0, 40));
$like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);

// Password-less and suspended accounts are not searchable people, and the
// mention parser only resolves names of up to four words, so only offer those.
$stmt = $pdo->prepare("SELECT id, name FROM users
    WHERE status = 'active' AND email_verified_at IS NOT NULL
      AND name LIKE ? ESCAPE '!'
    ORDER BY (name LIKE ? ESCAPE '!') DESC, CHAR_LENGTH(name), name
    LIMIT 12");
$stmt->execute(['%' . $like . '%', $like . '%']);

$users = [];
foreach ($stmt->fetchAll() as $row) {
    $name = (string)$row['name'];
    if (count(preg_split('/\s+/u', trim($name)) ?: []) > 4) continue;
    $users[] = ['id' => (int)$row['id'], 'name' => $name];
    if (count($users) === 8) break;
}

// "@admin" is a case-insensitive alias for the primary admin, so offer it too.
if ($q !== '' && stripos('admin', $q) === 0) {
    $adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
    if ($adminId > 0 && !in_array($adminId, array_column($users, 'id'), true)) {
        array_unshift($users, ['id' => $adminId, 'name' => 'admin']);
        $users = array_slice($users, 0, 8);
    }
}

json_response(['users' => $users]);
