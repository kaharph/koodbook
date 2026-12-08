<?php
/**
 * GIPHY search for the composer and comment pickers.
 *
 * The API key stays here: the browser only ever calls this endpoint, which
 * returns the small list of GIFs the picker draws. Results are cached for five
 * minutes because beta GIPHY keys allow 100 calls an hour.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
if (!$user) json_response(['ok' => false, 'error' => 'Sign in to search GIFs.'], 401);
if (GIPHY_API_KEY === '') {
    json_response(['ok' => false, 'error' => 'GIF search is not set up yet. Add a GIPHY API key to turn it on.'], 503);
}

$query = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($query) > 80) $query = mb_substr($query, 0, 80);

$cacheFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
    . 'koodbook-giphy-' . sha1(($query === '' ? 'trending' : 'search:' . mb_strtolower($query))) . '.json';
if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile)) < 300) {
    $cached = json_decode((string)file_get_contents($cacheFile), true);
    if (is_array($cached)) json_response($cached);
}

if (!rate_limit_attempt($pdo, 'gif_search', 60, 600, 'user:' . (int)$user['id'])) {
    json_response(['ok' => false, 'error' => 'Too many GIF searches. Try again in a few minutes.'], 429);
}

$endpoint = $query === '' ? 'trending' : 'search';
$params = [
    'api_key' => GIPHY_API_KEY,
    'limit' => '24',
    'rating' => 'pg-13',
    'lang' => 'en',
    'type' => 'gifs',
];
if ($endpoint === 'search') $params['q'] = $query;
$url = 'https://api.giphy.com/v1/gifs/' . $endpoint . '?' . http_build_query($params);

$raw = null;
if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => APP_NAME . ' GIF picker',
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (is_string($body) && $status < 400) $raw = $body;
} else {
    $context = stream_context_create(['http' => ['timeout' => 8, 'header' => "Accept: application/json\r\n"]]);
    $body = @file_get_contents($url, false, $context);
    if (is_string($body)) $raw = $body;
}
if ($raw === null) {
    json_response(['ok' => false, 'error' => 'GIPHY could not be reached. Try again in a moment.'], 502);
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    json_response(['ok' => false, 'error' => 'GIPHY sent an answer this app could not read.'], 502);
}

$gifs = [];
foreach ((array)($data['data'] ?? []) as $item) {
    $images = (array)($item['images'] ?? []);
    $preview = giphy_url((string)($images['fixed_width']['url'] ?? ''));
    $full = giphy_url((string)($images['downsized_medium']['url'] ?? ''))
        ?: giphy_url((string)($images['original']['url'] ?? ''))
        ?: giphy_url((string)($images['fixed_width']['url'] ?? ''));
    if ($preview === null || $full === null) continue;
    $gifs[] = [
        'id' => (string)($item['id'] ?? ''),
        'title' => mb_substr((string)($item['title'] ?? 'GIF'), 0, 80),
        'preview' => $preview,
        'url' => $full,
        'width' => (int)($images['fixed_width']['width'] ?? 0),
        'height' => (int)($images['fixed_width']['height'] ?? 0),
    ];
}

$payload = ['ok' => true, 'query' => $query, 'gifs' => $gifs];
@file_put_contents($cacheFile, json_encode($payload), LOCK_EX);
json_response($payload);
