<?php
declare(strict_types=1);

/**
 * Koodbook WebSocket server for 1:1 direct messages.
 *
 *   php ws-server.php
 *   (or double-click ws-start.bat in this folder)
 *
 * Browsers authenticate with a short-lived token from the ws_tokens table, so
 * this process never needs the PHP session cookie. Every message is written to
 * MySQL first; the socket only delivers it live. If this server is stopped,
 * messaging.php still works through normal form posts and polling.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// WebRTC offers/answers are larger than chat text, so allow room for an SDP.
const WS_MAX_MESSAGE_BYTES = 65536;
// A group call is a mesh (every member sends to every other member), so the
// number of streams grows fast. Keep the room small enough to stay usable.
const WS_ROOM_CALL_MAX = 6;

$host = getenv('WS_HOST') ?: '127.0.0.1';
$port = (int)(getenv('WS_PORT') ?: WS_PORT);

function ws_log(string $message): void {
    echo '[' . date('H:i:s') . '] ' . $message . PHP_EOL;
}

/* ---------- WebSocket framing ---------- */

function ws_frame(string $payload, int $opcode = 0x1): string {
    $length = strlen($payload);
    $head = chr(0x80 | $opcode);
    if ($length < 126) {
        $head .= chr($length);
    } elseif ($length < 65536) {
        $head .= chr(126) . pack('n', $length);
    } else {
        $head .= chr(127) . pack('J', $length);
    }
    return $head . $payload;
}

/** Read one frame from the start of $buffer; null until it is complete. */
function ws_read_frame(string $buffer, int &$consumed): ?array {
    $total = strlen($buffer);
    if ($total < 2) return null;
    $first = ord($buffer[0]);
    $second = ord($buffer[1]);
    $opcode = $first & 0x0F;
    $masked = ($second & 0x80) !== 0;
    $payloadLength = $second & 0x7F;
    $offset = 2;
    if ($payloadLength === 126) {
        if ($total < 4) return null;
        $payloadLength = unpack('n', substr($buffer, 2, 2))[1];
        $offset = 4;
    } elseif ($payloadLength === 127) {
        if ($total < 10) return null;
        $payloadLength = unpack('J', substr($buffer, 2, 8))[1];
        $offset = 10;
    }
    if ($payloadLength > 1048576) return ['opcode' => 0x8, 'payload' => ''];
    $mask = '';
    if ($masked) {
        if ($total < $offset + 4) return null;
        $mask = substr($buffer, $offset, 4);
        $offset += 4;
    }
    if ($total < $offset + $payloadLength) return null;
    $payload = substr($buffer, $offset, $payloadLength);
    if ($masked && $mask !== '') {
        for ($i = 0; $i < $payloadLength; $i++) {
            $payload[$i] = $payload[$i] ^ $mask[$i % 4];
        }
    }
    $consumed = $offset + $payloadLength;
    return ['opcode' => $opcode, 'payload' => $payload];
}

function ws_handshake(string $request): ?string {
    if (!preg_match('#^GET\s+\S+\s+HTTP/1\.1#i', $request)) return null;
    if (!preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $request, $match)) return null;
    // Only pages served from this app may open a socket. The allowed hosts come
    // from the configured public origin (APP_URL / KOODBOOK_APP_URL) plus any
    // extra hosts in KOODBOOK_WS_ALLOWED_ORIGINS, with localhost always allowed
    // for local development.
    if (preg_match('/Origin:\s*https?:\/\/([^\s\/]+)/i', $request, $origin)) {
        $originHost = strtolower(preg_replace('/:\d+$/', '', $origin[1]));
        $allowed = ['localhost', '127.0.0.1', '::1', '[::1]'];
        foreach ([getenv('KOODBOOK_APP_URL') ?: '', defined('APP_URL') ? APP_URL : ''] as $candidate) {
            $candidate = trim((string)$candidate);
            if ($candidate === '') continue;
            $parsed = parse_url($candidate);
            if (!empty($parsed['host'])) $allowed[] = strtolower((string)$parsed['host']);
        }
        $extra = (string)(getenv('KOODBOOK_WS_ALLOWED_ORIGINS') ?: getenv('WS_ALLOWED_ORIGINS') ?: '');
        foreach (explode(',', $extra) as $host) {
            $host = trim($host);
            if ($host !== '') $allowed[] = strtolower($host);
        }
        $allowed = array_values(array_unique($allowed));
        if (!in_array($originHost, $allowed, true)) return null;
    }
    $accept = base64_encode(sha1(trim($match[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    return "HTTP/1.1 101 Switching Protocols\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: Upgrade\r\n"
        . "Sec-WebSocket-Accept: {$accept}\r\n\r\n";
}

/* ---------- database ---------- */

function ws_db(callable $work): mixed {
    global $pdo;
    try {
        return $work($pdo);
    } catch (PDOException $e) {
        // MySQL can drop an idle connection; reconnect once.
        $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        return $work($pdo);
    }
}

/* ---------- client helpers ---------- */

function ws_send(array &$clients, int $clientId, array $payload): void {
    if (!isset($clients[$clientId])) return;
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (@fwrite($clients[$clientId]['socket'], ws_frame($json)) === false) {
        ws_close($clients, $clientId);
    }
}

function ws_room_member_ids(int $conversationId): array {
    return ws_db(function (PDO $pdo) use ($conversationId) {
        $stmt = $pdo->prepare('SELECT user_id FROM conversation_participants WHERE conversation_id = ?');
        $stmt->execute([$conversationId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    });
}

/** Send a room-call event to every member of a call, except one account. */
function ws_room_call_broadcast(array &$clients, array $roomCalls, int $conversationId, array $payload, int $exceptUserId = 0): void {
    foreach ($roomCalls[$conversationId] ?? [] as $userId => $name) {
        if ((int)$userId === $exceptUserId) continue;
        foreach ($clients as $otherId => $other) {
            if ((int)($other['user_id'] ?? 0) === (int)$userId) ws_send($clients, $otherId, $payload);
        }
    }
}

/** Tell the other members, wherever they are on the site, that a call started. */
function ws_room_call_invite(array &$clients, array $roomCalls, int $conversationId, int $starterId, string $starterName, string $media = 'video', int $onlyUserId = 0): void {
    $info = ws_db(function (PDO $pdo) use ($conversationId): array {
        $members = $pdo->prepare('SELECT user_id FROM conversation_participants WHERE conversation_id = ?');
        $members->execute([$conversationId]);
        $row = $pdo->prepare('SELECT c.title, c.project_id, p.title AS project_title
            FROM conversations c LEFT JOIN posts p ON p.id = c.project_id
            WHERE c.id = ?');
        $row->execute([$conversationId]);
        return [
            'members' => array_map('intval', $members->fetchAll(PDO::FETCH_COLUMN)),
            'conversation' => $row->fetch() ?: [],
        ];
    });
    if (!is_array($info) || empty($info['members'])) return;
    $conversation = $info['conversation'];
    $title = trim((string)($conversation['project_title'] ?? ''));
    if ($title === '') $title = trim((string)($conversation['title'] ?? ''));
    $isRoom = !empty($conversation['project_id']);
    $media = $media === 'audio' ? 'audio' : 'video';
    $url = $isRoom
        ? 'room.php?id=' . (int)$conversation['project_id']
        : 'messages.php?group=' . $conversationId . '&joincall=1'
            . ($media === 'audio' ? '&media=audio' : '');
    $invite = [
        'type' => 'room_call',
        'action' => 'invite',
        'conversation_id' => $conversationId,
        'title' => $title !== '' ? $title : 'a group chat',
        'from' => $starterId,
        'from_name' => $starterName,
        'url' => $url,
        'room' => $isRoom,
        'media' => $media,
    ];
    global $roomCallNotified;
    $sent = 0;
    $told = [];
    foreach ($clients as $otherId => $other) {
        $memberId = (int)($other['user_id'] ?? 0);
        if ($memberId <= 0) continue;
        if ($memberId === $starterId && $onlyUserId === 0) continue;
        if ($onlyUserId > 0 && $memberId !== $onlyUserId) continue;
        if (!in_array($memberId, $info['members'], true)) continue;
        if (isset($roomCalls[$conversationId][$memberId])) continue;
        // A member is told about this call once. A later page load, an answer
        // or a leave must not bring the same notice back.
        if ($onlyUserId === 0 && !empty($roomCallNotified[$conversationId][$memberId])) continue;
        ws_send($clients, $otherId, $invite);
        // Every connection of this member is told; the mark waits until the
        // loop ends so the second tab is not skipped.
        $told[$memberId] = true;
        $sent++;
    }
    foreach (array_keys($told) as $toldId) {
        $roomCallNotified[$conversationId][$toldId] = true;
    }
    ws_log("room_call invite {$conversationId} from {$starterId} to {$sent} connection(s)");
}

/**
 * A member who opens the site during a group call was not there when it
 * started, so no invite reached them. Send the same notice to their new
 * connection: the pop-up card then shows on any page, as a one-to-one call
 * does. A group call notice, not a call, so nothing is written here.
 */
function ws_room_call_notice_running(array &$clients, int $clientId, int $userId): void {
    global $roomCalls, $roomCallInfo, $roomCallNotified;
    if (!$roomCalls || $userId <= 0) return;
    $mine = ws_db(function (PDO $pdo) use ($userId): array {
        $stmt = $pdo->prepare('SELECT conversation_id FROM conversation_participants WHERE user_id = ?');
        $stmt->execute([$userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    });
    if (!$mine) return;
    foreach ($roomCalls as $conversationId => $seats) {
        $conversationId = (int)$conversationId;
        if (!in_array($conversationId, $mine, true)) continue;
        // Already in the call: the panel is their place, not a notice.
        if (isset($seats[$userId])) continue;
        // Told once for this call: no second notice on the next page load,
        // whether they joined, declined or left it.
        if (!empty($roomCallNotified[$conversationId][$userId])) continue;
        $info = $roomCallInfo[$conversationId] ?? [];
        $starterId = (int)($info['started_by'] ?? array_key_first($seats));
        ws_room_call_invite(
            $clients,
            $roomCalls,
            $conversationId,
            $starterId,
            (string)($seats[$starterId] ?? 'A member'),
            (string)($info['media'] ?? 'video'),
            $userId
        );
        ws_log("room_call {$conversationId} running, notice sent to {$userId}");
    }
}

/**
 * Take an account out of a room call and tell the people still in it. Another
 * tab of the same account can hold the same seat, so the seat is only removed
 * after the last connection of that account left.
 */
function ws_room_call_leave(array &$clients, array &$roomCalls, int $conversationId, int $userId, string $reason = ''): void {
    if (!isset($roomCalls[$conversationId][$userId])) return;
    foreach ($clients as $other) {
        if ((int)($other['user_id'] ?? 0) === $userId
            && (int)($other['room_call'] ?? 0) === $conversationId) {
            return;
        }
    }
    global $roomCallInfo;
    unset($roomCalls[$conversationId][$userId]);
    if (!$roomCalls[$conversationId]) {
        unset($roomCalls[$conversationId]);
        // Everyone has left, so the call is over: one entry for the room.
        ws_room_call_close($clients, $conversationId);
        return;
    }
    // The host left while others stayed: the longest-present member runs the
    // call from now on, so its controls do not go dead.
    if ((int)($roomCallInfo[$conversationId]['host'] ?? 0) === $userId) {
        $nextHost = (int)array_key_first($roomCalls[$conversationId]);
        $roomCallInfo[$conversationId]['host'] = $nextHost;
        ws_room_call_broadcast($clients, $roomCalls, $conversationId, [
            'type' => 'room_call',
            'action' => 'host',
            'conversation_id' => $conversationId,
            'peer_id' => $nextHost,
        ]);
    }
    ws_room_call_broadcast($clients, $roomCalls, $conversationId, [
        'type' => 'room_call',
        'action' => 'peer_left',
        'conversation_id' => $conversationId,
        'peer_id' => $userId,
        // "kicked" tells the others the host removed this member.
        'reason' => $reason,
    ]);
}

/**
 * Write one chat entry when the last member leaves a group call. It says how
 * long the call lasted and how many people were in it, so the rest of the room
 * hears about a call it missed.
 */
function ws_room_call_close(array &$clients, int $conversationId): void {
    global $roomCallInfo, $roomCallNotified;
    $info = $roomCallInfo[$conversationId] ?? null;
    if (!$info) return;
    unset($roomCallInfo[$conversationId]);
    // The next call in this chat starts its notices fresh.
    unset($roomCallNotified[$conversationId]);
    // A member may still hold the notice card for this call. Tell every
    // member's connection the call is over so the card closes itself.
    $memberIds = ws_room_member_ids($conversationId);
    $ended = ['type' => 'room_call', 'action' => 'ended', 'conversation_id' => $conversationId];
    foreach ($clients as $otherId => $other) {
        if (in_array((int)($other['user_id'] ?? 0), $memberIds, true)) {
            ws_send($clients, $otherId, $ended);
        }
    }
    $seconds = max(0, (int)round(microtime(true) - (float)$info['started_at']));
    $message = ws_db(fn(PDO $pdo) => record_group_call_log($pdo, $conversationId, (int)$info['started_by'], [
        'media' => (string)($info['media'] ?? 'video'),
        'status' => 'answered',
        'seconds' => $seconds,
        'people' => (int)$info['people'],
    ]));
    if (!$message) {
        ws_log("group call {$conversationId} ended: chat entry not written");
        return;
    }
    $outgoing = ['type' => 'message', 'message' => $message, 'client_id' => null];
    foreach ($clients as $otherId => $other) {
        if (in_array((int)($other['user_id'] ?? 0), $memberIds, true)) {
            ws_send($clients, $otherId, $outgoing);
        }
    }
    ws_log("group call {$conversationId} ended after {$seconds}s with {$info['people']} people, logged as message {$message['id']}");
}

function ws_online_ids(array $clients): array {
    $ids = [];
    foreach ($clients as $client) {
        if (!empty($client['user_id'])) $ids[(int)$client['user_id']] = true;
    }
    return array_keys($ids);
}

function ws_close(array &$clients, int $clientId): void {
    if (!isset($clients[$clientId])) return;
    $userId = (int)($clients[$clientId]['user_id'] ?? 0);
    $conversationId = (int)($clients[$clientId]['room_call'] ?? 0);
    @fclose($clients[$clientId]['socket']);
    unset($clients[$clientId]);
    if ($conversationId > 0 && $userId > 0) {
        global $roomCalls;
        ws_room_call_leave($clients, $roomCalls, $conversationId, $userId);
    }
    if ($userId > 0 && !in_array($userId, ws_online_ids($clients), true)) {
        foreach ($clients as $otherId => $other) {
            if (!empty($other['user_id'])) {
                ws_send($clients, $otherId, ['type' => 'presence', 'user_id' => $userId, 'online' => false]);
            }
        }
    }
}

/* ---------- protocol ---------- */

function ws_handle(array &$clients, int $clientId, string $payload, array &$calls): void {
    global $roomCalls, $roomCallInfo, $roomCallNotified;
    $data = json_decode($payload, true);
    if (!is_array($data)) return;
    $type = (string)($data['type'] ?? '');

    if ($type === 'auth') {
        $token = (string)($data['token'] ?? '');
        $user = $token === '' ? null : ws_db(function (PDO $pdo) use ($token) {
            $stmt = $pdo->prepare("SELECT u.id, u.name, u.role FROM ws_tokens t JOIN users u ON u.id = t.user_id
                WHERE t.token = ? AND t.expires_at > NOW() AND u.status = 'active' LIMIT 1");
            $stmt->execute([$token]);
            return $stmt->fetch() ?: null;
        });
        if (!$user) {
            ws_send($clients, $clientId, ['type' => 'error', 'message' => 'Authentication failed. Reload the page.']);
            ws_close($clients, $clientId);
            return;
        }
        $userId = (int)$user['id'];
        $clients[$clientId]['user_id'] = $userId;
        $clients[$clientId]['name'] = (string)$user['name'];
        $clients[$clientId]['role'] = (string)($user['role'] ?? '');
        $clients[$clientId]['post_id'] = 0;
        ws_send($clients, $clientId, [
            'type' => 'auth',
            'user_id' => $userId,
            'online' => ws_online_ids($clients),
        ]);
        foreach ($clients as $otherId => $other) {
            if ($otherId !== $clientId && !empty($other['user_id'])) {
                ws_send($clients, $otherId, ['type' => 'presence', 'user_id' => $userId, 'online' => true]);
            }
        }
        // A call may already be running in one of their chats.
        ws_room_call_notice_running($clients, $clientId, $userId);
        ws_log("user {$userId} authenticated");
        return;
    }

    // App-level heartbeat: a browser cannot see protocol pings, so the page
    // asks for a pong and closes the socket itself when answers stop.
    if ($type === 'ping') {
        $clients[$clientId]['last_seen'] = time();
        ws_send($clients, $clientId, ['type' => 'pong', 'at' => date('c')]);
        return;
    }

    $userId = (int)($clients[$clientId]['user_id'] ?? 0);
    if ($userId === 0) return; // authenticate first

    // A comment box asks to watch one post. Visibility is checked here, so a
    // viewer who cannot see the post never receives typing events for it.
    if ($type === 'watch') {
        $postId = (int)($data['post_id'] ?? 0);
        $clients[$clientId]['post_id'] = 0;
        $allowed = $postId > 0 && ws_db(function (PDO $pdo) use ($postId, $userId): bool {
            $stmt = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id = ?');
            $stmt->execute([$postId]);
            $post = $stmt->fetch();
            return $post ? can_view_post($pdo, $post, ['id' => $userId]) : false;
        });
        if ($allowed) $clients[$clientId]['post_id'] = $postId;
        ws_send($clients, $clientId, ['type' => 'watching', 'post_id' => $allowed ? $postId : 0]);
        return;
    }

    // "Someone is typing" for the post this connection is watching. Only the
    // other viewers of that same post hear about it, at most once a second.
    // Chat typing carries no post_id, so it must fall through to the direct and
    // room handlers further down instead of being dropped here.
    if ($type === 'typing' && (int)($data['post_id'] ?? 0) > 0) {
        $postId = (int)($clients[$clientId]['post_id'] ?? 0);
        if ($postId <= 0 || $postId !== (int)($data['post_id'] ?? 0)) return;
        $now = time();
        if ($now - (int)($clients[$clientId]['last_typing'] ?? 0) < 1) return;
        $clients[$clientId]['last_typing'] = $now;
        $typing = [
            'type' => 'comment_typing',
            'post_id' => $postId,
            'user_id' => $userId,
            // Plain text: the page prints this without parsing markup.
            'name' => (($clients[$clientId]['role'] ?? '') === 'admin' ? 'Admin ' : '')
                . (string)($clients[$clientId]['name'] ?? 'Someone'),
        ];
        foreach ($clients as $otherId => $other) {
            if ($otherId !== $clientId
                && (int)($other['post_id'] ?? 0) === $postId
                && (int)($other['user_id'] ?? 0) !== $userId) {
                ws_send($clients, $otherId, $typing);
            }
        }
        return;
    }

    // Group video call inside a project room or group chat. The socket only
    // relays SDP and ICE candidates; audio and video flow peer-to-peer between
    // the members in the call. Membership is checked on every event, so a
    // stranger cannot join a call or receive its media.
    if ($type === 'room_call') {
        $conversationId = (int)($data['conversation_id'] ?? 0);
        $action = (string)($data['action'] ?? '');
        if ($conversationId <= 0
            || !in_array($action, ['join', 'leave', 'signal', 'state', 'mute', 'unmute', 'kick', 'status', 'add'], true)) return;
        if (!ws_db(fn(PDO $pdo) => is_project_room_member($pdo, $conversationId, $userId))) {
            ws_send($clients, $clientId, ['type' => 'error', 'message' => 'You are not a member of this conversation.']);
            return;
        }

        // A member who opens the chat during a call asks whether one is running.
        if ($action === 'status') {
            $people = array_values($roomCalls[$conversationId] ?? []);
            ws_send($clients, $clientId, [
                'type' => 'room_call',
                'action' => 'status',
                'conversation_id' => $conversationId,
                'active' => !empty($people),
                'count' => count($people),
                'names' => $people,
                'host' => (int)($roomCallInfo[$conversationId]['host'] ?? 0),
                'media' => (string)($roomCallInfo[$conversationId]['media'] ?? 'video'),
            ]);
            return;
        }

        // A member of the call adds another developer to the group chat, and
        // that person is asked to join the call. Only a group chat takes a new
        // member; a project room has its own member list.
        if ($action === 'add') {
            if (!isset($roomCalls[$conversationId][$userId])) return;
            $target = (int)($data['user_id'] ?? 0);
            if ($target <= 0 || $target === $userId) return;
            $info = ws_db(function (PDO $pdo) use ($conversationId, $target): array {
                $row = $pdo->prepare('SELECT title, project_id FROM conversations WHERE id = ?');
                $row->execute([$conversationId]);
                $member = $pdo->prepare('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
                $member->execute([$conversationId, $target]);
                $person = $pdo->prepare("SELECT id, name FROM users WHERE id = ? AND status = 'active'");
                $person->execute([$target]);
                return [
                    'conversation' => $row->fetch() ?: [],
                    'is_member' => (int)$member->fetchColumn() > 0,
                    'person' => $person->fetch() ?: [],
                ];
            });
            $name = (string)($info['person']['name'] ?? '');
            $failed = 'That person could not be added to the call.';
            if (empty($info['conversation']['title']) || (int)($info['conversation']['project_id'] ?? 0) > 0) {
                $failed = 'People can only be added in a group chat.';
            } elseif ($info['is_member']) {
                $failed = ($name !== '' ? $name : 'That person') . ' is already in this chat.';
            } elseif (empty($info['person'])) {
                $failed = 'That person could not be found.';
            } else {
                $added = ws_db(function (PDO $pdo) use ($conversationId, $target): bool {
                    try {
                        $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id, role, last_read_at) VALUES (?, ?, 'member', NOW())")
                            ->execute([$conversationId, $target]);
                        $pdo->prepare('UPDATE conversations SET updated_at = NOW() WHERE id = ?')->execute([$conversationId]);
                        return true;
                    } catch (Throwable $e) {
                        return false;
                    }
                });
                if ($added) {
                    // The new member sees the same call card as every other member.
                    ws_room_call_invite(
                        $clients,
                        $roomCalls,
                        $conversationId,
                        $userId,
                        (string)($clients[$clientId]['name'] ?? 'Someone'),
                        (string)($roomCallInfo[$conversationId]['media'] ?? 'video'),
                        $target
                    );
                    ws_send($clients, $clientId, [
                        'type' => 'room_call',
                        'action' => 'added',
                        'conversation_id' => $conversationId,
                        'user_id' => $target,
                        'name' => $name,
                    ]);
                    ws_log("room_call {$conversationId} added user {$target} by {$userId}");
                    return;
                }
            }
            ws_send($clients, $clientId, [
                'type' => 'room_call',
                'action' => 'add_failed',
                'conversation_id' => $conversationId,
                'user_id' => $target,
                'message' => $failed,
            ]);
            return;
        }

        if ($action === 'join') {
            $media = (string)($data['media'] ?? '') === 'audio' ? 'audio' : 'video';
            $users = $roomCalls[$conversationId] ?? [];
            if (!isset($users[$userId]) && count($users) >= WS_ROOM_CALL_MAX) {
                ws_send($clients, $clientId, [
                    'type' => 'room_call',
                    'action' => 'full',
                    'conversation_id' => $conversationId,
                    'limit' => WS_ROOM_CALL_MAX,
                ]);
                return;
            }
            // The people already in the call answer; the new member offers.
            $peers = [];
            foreach ($users as $peerId => $peerName) {
                if ((int)$peerId !== $userId) $peers[] = ['id' => (int)$peerId, 'name' => (string)$peerName];
            }
            $name = (string)($clients[$clientId]['name'] ?? 'Someone');
            $roomCalls[$conversationId][$userId] = $name;
            // A member in the call has answered it: no notice for them again.
            $roomCallNotified[$conversationId][$userId] = true;
            $clients[$clientId]['room_call'] = $conversationId;
            // Remember the call so one chat entry can be written when it ends.
            if (!isset($roomCallInfo[$conversationId])) {
                $roomCallInfo[$conversationId] = [
                    'started_by' => $userId,
                    'started_at' => microtime(true),
                    'people' => 0,
                    // The member who started the call runs it: they may mute or
                    // remove the others.
                    'host' => $userId,
                    // A chat group call can be a voice call; the notice and the
                    // entry in the thread name the kind it was.
                    'media' => $media,
                ];
            }
            $roomCallInfo[$conversationId]['people'] = max(
                (int)$roomCallInfo[$conversationId]['people'],
                count($roomCalls[$conversationId])
            );
            ws_send($clients, $clientId, [
                'type' => 'room_call',
                'action' => 'joined',
                'conversation_id' => $conversationId,
                'peers' => $peers,
                'limit' => WS_ROOM_CALL_MAX,
                'host' => (int)($roomCallInfo[$conversationId]['host'] ?? $userId),
            ]);
            ws_room_call_broadcast($clients, $roomCalls, $conversationId, [
                'type' => 'room_call',
                'action' => 'peer_joined',
                'conversation_id' => $conversationId,
                'peer' => ['id' => $userId, 'name' => $name],
                'host' => (int)($roomCallInfo[$conversationId]['host'] ?? $userId),
            ], $userId);
            // A call that starts now: ask the other members to join, wherever
            // they are on the site, so a group call is not missed.
            if (count($users) === 0) {
                ws_room_call_invite($clients, $roomCalls, $conversationId, $userId, $name, $media);
            }
            ws_log("room_call join {$conversationId} by {$userId}");
            return;
        }

        if ($action === 'leave') {
            $clients[$clientId]['room_call'] = 0;
            ws_room_call_leave($clients, $roomCalls, $conversationId, $userId);
            ws_log("room_call leave {$conversationId} by {$userId}");
            return;
        }

        // A member reports that their microphone or camera changed. Only
        // people inside the call hear it, and nothing else is sent.
        if ($action === 'state') {
            if (!isset($roomCalls[$conversationId][$userId])) return;
            $to = (int)($data['to'] ?? 0);
            $outgoing = [
                'type' => 'room_call',
                'action' => 'state',
                'conversation_id' => $conversationId,
                'from' => $userId,
                'payload' => [
                    'muted' => !empty($data['payload']['muted']),
                    'camera' => !empty($data['payload']['camera']),
                ],
            ];
            $sentTo = 0;
            foreach ($roomCalls[$conversationId] as $peerId => $peerName) {
                if ((int)$peerId === $userId) continue;
                if ($to > 0 && (int)$peerId !== $to) continue;
                foreach ($clients as $otherId => $other) {
                    if ((int)($other['user_id'] ?? 0) === (int)$peerId) {
                        ws_send($clients, $otherId, $outgoing);
                        $sentTo++;
                    }
                }
            }
            ws_log("room_call state {$conversationId} from {$userId} (muted=" . ($outgoing['payload']['muted'] ? '1' : '0')
                . ', camera=' . ($outgoing['payload']['camera'] ? '1' : '0') . ") to {$sentTo} peer(s)");
            return;
        }

        // Host controls. Only the member who started the call may ask somebody
        // to mute or unmute, or remove them from it.
        $hostId = (int)($roomCallInfo[$conversationId]['host'] ?? 0);
        if ($action === 'mute' || $action === 'unmute' || $action === 'kick') {
            $target = (int)($data['peer_id'] ?? 0);
            if ($hostId !== $userId || $target <= 0 || $target === $userId) {
                ws_send($clients, $clientId, [
                    'type' => 'error',
                    'message' => 'Only the person who started the call can do that.',
                ]);
                return;
            }
            if (!isset($roomCalls[$conversationId][$target])) return;
            if ($action === 'mute' || $action === 'unmute') {
                foreach ($clients as $otherId => $other) {
                    if ((int)($other['user_id'] ?? 0) === $target) {
                        ws_send($clients, $otherId, [
                            'type' => 'room_call',
                            'action' => $action,
                            'conversation_id' => $conversationId,
                            'peer_id' => $target,
                            'by' => $userId,
                        ]);
                    }
                }
                ws_log("room_call host {$userId} {$action}d {$target} in {$conversationId}");
                return;
            }
            // Kick: drop the member from the call, then tell both sides.
            $name = (string)($roomCalls[$conversationId][$target] ?? 'A member');
            foreach ($clients as $otherId => $other) {
                if ((int)($other['user_id'] ?? 0) === $target) {
                    $clients[$otherId]['room_call'] = 0;
                    ws_send($clients, $otherId, [
                        'type' => 'room_call',
                        'action' => 'kicked',
                        'conversation_id' => $conversationId,
                        'peer_id' => $target,
                        'by' => $userId,
                    ]);
                }
            }
            ws_room_call_leave($clients, $roomCalls, $conversationId, $target, 'kicked');
            ws_log("room_call host {$userId} removed {$name} ({$target}) from {$conversationId}");
            return;
        }

        // signal: an offer, an answer, or one ICE candidate, for one member.
        // A member who left or was removed cannot signal into the call.
        if (!isset($roomCalls[$conversationId][$userId])) return;
        $to = (int)($data['to'] ?? 0);
        if ($to <= 0 || $to === $userId || !isset($roomCalls[$conversationId][$to])) return;
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        $kind = (string)($payload['kind'] ?? '');
        $relay = ['kind' => $kind];
        if ($kind === 'offer' || $kind === 'answer') {
            $sdp = is_string($payload['sdp'] ?? null) ? substr($payload['sdp'], 0, 40000) : '';
            if ($sdp === '') return;
            $relay['sdp'] = $sdp;
        } else {
            $candidate = is_string($payload['candidate'] ?? null) ? substr($payload['candidate'], 0, 2000) : '';
            if ($candidate === '') return;
            $relay = [
                'kind' => 'candidate',
                'candidate' => $candidate,
                'sdpMid' => is_string($payload['sdpMid'] ?? null) ? substr($payload['sdpMid'], 0, 64) : null,
                'sdpMLineIndex' => isset($payload['sdpMLineIndex']) ? (int)$payload['sdpMLineIndex'] : null,
            ];
        }
        $outgoing = [
            'type' => 'room_call',
            'action' => 'signal',
            'conversation_id' => $conversationId,
            'from' => $userId,
            'from_name' => (string)($clients[$clientId]['name'] ?? 'Someone'),
            'payload' => $relay,
        ];
        foreach ($clients as $otherId => $other) {
            if ((int)($other['user_id'] ?? 0) === $to) ws_send($clients, $otherId, $outgoing);
        }
        return;
    }

    if ($type === 'send') {
        $to = (int)($data['to'] ?? 0);
        $body = (string)($data['body'] ?? '');
        $clientMessageId = (string)($data['client_id'] ?? '');
        $replyTo = (int)($data['reply_to'] ?? 0);

        // Same per-user flood budget as the HTTP send path.
        if (!ws_db(fn(PDO $pdo) => rate_limit_attempt($pdo, 'chat_send', 120, 60, 'user:' . $userId))) {
            ws_send($clients, $clientId, ['type' => 'error', 'message' => 'You are sending messages too quickly. Please slow down.', 'client_id' => $clientMessageId]);
            return;
        }

        // Group chat or project room: broadcast to every member who is online.
        $conversationId = (int)($data['conversation_id'] ?? 0);
        if ($conversationId > 0) {
            $room = ws_db(function (PDO $pdo) use ($conversationId) {
                $stmt = $pdo->prepare('SELECT id, project_id, title FROM conversations WHERE id = ?');
                $stmt->execute([$conversationId]);
                return $stmt->fetch() ?: null;
            });
            if (!$room || ($room['project_id'] === null && $room['title'] === null)
                || !ws_db(fn(PDO $pdo) => is_project_room_member($pdo, $conversationId, $userId))) {
                ws_send($clients, $clientId, ['type' => 'error', 'message' => 'You are not a member of this conversation.', 'client_id' => $clientMessageId]);
                return;
            }
            try {
                $message = ws_db(fn(PDO $pdo) => send_room_message($pdo, $conversationId, $userId, $body, null, $replyTo, $clientMessageId));
            } catch (Throwable $e) {
                ws_send($clients, $clientId, ['type' => 'error', 'message' => $e->getMessage(), 'client_id' => $clientMessageId]);
                return;
            }
            $memberIds = ws_room_member_ids($conversationId);
            $outgoing = ['type' => 'message', 'message' => $message, 'client_id' => $clientMessageId];
            foreach ($clients as $otherId => $other) {
                if (in_array((int)($other['user_id'] ?? 0), $memberIds, true)) {
                    ws_send($clients, $otherId, $outgoing);
                }
            }
            if ($replyTo > 0 && empty($message['reply'])) {
                // The quoted message was deleted before this reply arrived.
                ws_send($clients, $clientId, ['type' => 'reply_dropped', 'message_id' => $replyTo]);
            }
            ws_log("chat message {$message['id']} in conversation {$conversationId} from {$userId}");
            return;
        }

        try {
            $message = ws_db(fn(PDO $pdo) => send_direct_message($pdo, $userId, $to, $body, null, $replyTo, $clientMessageId));
        } catch (Throwable $e) {
            ws_send($clients, $clientId, ['type' => 'error', 'message' => $e->getMessage(), 'client_id' => $clientMessageId]);
            return;
        }
        $outgoing = ['type' => 'message', 'message' => $message, 'client_id' => $clientMessageId];
        foreach ($clients as $otherId => $other) {
            if (in_array((int)($other['user_id'] ?? 0), [$to, $userId], true)) {
                ws_send($clients, $otherId, $outgoing);
            }
        }
        if ($replyTo > 0 && empty($message['reply'])) {
            // The quoted message was deleted before this reply arrived.
            ws_send($clients, $clientId, ['type' => 'reply_dropped', 'message_id' => $replyTo]);
        }
        ws_log("message {$message['id']} delivered from {$userId} to {$to}");
        return;
    }

    if ($type === 'read') {
        $conversationId = (int)($data['conversation_id'] ?? 0);
        if ($conversationId > 0) {
            if (ws_db(fn(PDO $pdo) => is_project_room_member($pdo, $conversationId, $userId))) {
                ws_db(fn(PDO $pdo) => mark_conversation_read($pdo, $conversationId, $userId));
            }
            return;
        }
        $peerId = (int)($data['peer_id'] ?? 0);
        $conversationId = ws_db(fn(PDO $pdo) => find_direct_conversation($pdo, $userId, $peerId));
        if ($conversationId === null) return;
        ws_db(fn(PDO $pdo) => mark_conversation_read($pdo, $conversationId, $userId));
        foreach ($clients as $otherId => $other) {
            if ((int)($other['user_id'] ?? 0) === $peerId) {
                ws_send($clients, $otherId, [
                    'type' => 'read',
                    'conversation_id' => $conversationId,
                    'by' => $userId,
                    'at' => date('c'),
                ]);
            }
        }
        return;
    }

    // 1:1 call signaling. The socket only relays; audio/video flows
    // peer-to-peer. Both sides must belong to the same direct conversation,
    // so a call cannot be pushed to an arbitrary account.
    if ($type === 'call') {
        $to = (int)($data['to'] ?? 0);
        $action = (string)($data['action'] ?? '');
        $callId = substr(trim((string)($data['call_id'] ?? '')), 0, 64);
        if ($to <= 0 || $to === $userId || $callId === ''
            || !in_array($action, ['invite', 'accept', 'decline', 'end', 'signal', 'move', 'add', 'handoff'], true)) {
            return;
        }
        if (ws_db(fn(PDO $pdo) => find_direct_conversation($pdo, $userId, $to)) === null) {
            ws_send($clients, $clientId, ['type' => 'error', 'message' => 'Calls are only available inside a direct conversation.']);
            return;
        }

        // The call continues in a group chat: the one-to-one chat keeps no call
        // entry, because the call did not end there.
        if ($action === 'handoff') {
            unset($calls[$callId]);
            return;
        }

        // Add a person to a running one-to-one call. A new group chat is made
        // for the three people and both people in the call move into its call
        // in place; the one-to-one chat stays exactly as it was.
        if ($action === 'add') {
            $addUserId = (int)($data['user_id'] ?? 0);
            if ($addUserId <= 0 || $addUserId === $userId || $addUserId === $to) return;
            $addMedia = ($data['media'] ?? '') === 'audio' ? 'audio' : 'video';
            // One group chat per call. A second click, or a retry after a slow
            // answer, must not make another chat and must not move the call a
            // second time; the same answer is sent again instead.
            $made = $calls[$callId]['group_id'] ?? 0;
            if ($made > 0) {
                if ((int)($calls[$callId]['group_user'] ?? 0) !== $addUserId) {
                    ws_send($clients, $clientId, ['type' => 'error', 'message' => 'This call already moved into a group chat.']);
                    return;
                }
                $group = [
                    'id' => (int)$made,
                    'title' => (string)($calls[$callId]['group_title'] ?? ''),
                    'name' => (string)($calls[$callId]['group_name'] ?? ''),
                ];
            } else {
                $group = ws_db(function (PDO $pdo) use ($userId, $to, $addUserId): ?array {
                    $stmt = $pdo->prepare("SELECT id, name FROM users WHERE status = 'active' AND id IN (?, ?, ?)");
                    $stmt->execute([$userId, $to, $addUserId]);
                    $names = [];
                    foreach ($stmt->fetchAll() as $row) $names[(int)$row['id']] = (string)$row['name'];
                    if (!isset($names[$userId], $names[$to], $names[$addUserId])) return null;
                    $title = mb_substr(implode(', ', [$names[$userId], $names[$to], $names[$addUserId]]), 0, 120);
                    try {
                        $id = create_group_conversation($pdo, $userId, $title, [$to, $addUserId]);
                    } catch (Throwable $e) {
                        return null;
                    }
                    return ['id' => $id, 'title' => $title, 'name' => $names[$addUserId]];
                });
                if (!is_array($group)) {
                    ws_send($clients, $clientId, ['type' => 'error', 'message' => 'That person could not be added to the call.']);
                    return;
                }
                // Remember the chat, so a repeat of this request reuses it.
                if (isset($calls[$callId])) {
                    $calls[$callId]['group_id'] = (int)$group['id'];
                    $calls[$callId]['group_user'] = $addUserId;
                    $calls[$callId]['group_title'] = (string)$group['title'];
                    $calls[$callId]['group_name'] = (string)$group['name'];
                }
            }
            // The other person in the call follows into the group call.
            $move = [
                'type' => 'call',
                'action' => 'move',
                'from' => $userId,
                'from_name' => (string)($clients[$clientId]['name'] ?? 'Someone'),
                'call_id' => $callId,
                'conversation_id' => (int)$group['id'],
                'title' => (string)$group['title'],
                'media' => $addMedia,
            ];
            foreach ($clients as $otherId => $other) {
                if ((int)($other['user_id'] ?? 0) === $to) ws_send($clients, $otherId, $move);
            }
            ws_send($clients, $clientId, [
                'type' => 'call',
                'action' => 'added',
                'from' => $userId,
                'call_id' => $callId,
                'conversation_id' => (int)$group['id'],
                'title' => (string)$group['title'],
                'media' => $addMedia,
                'user_id' => $addUserId,
                'name' => (string)$group['name'],
            ]);
            ws_log("call {$callId} added user {$addUserId} into group {$group['id']}");
            return;
        }
        // A second tab of the same person must not answer a call that another
        // tab already answered. The first answer wins.
        if ($action === 'accept' && isset($calls[$callId]) && (float)$calls[$callId]['answered_at'] > 0.0) {
            ws_send($clients, $clientId, [
                'type' => 'call',
                'action' => 'answered_elsewhere',
                'call_id' => $callId,
            ]);
            return;
        }

        $outgoing = [
            'type' => 'call',
            'action' => $action,
            'from' => $userId,
            'from_name' => (string)($clients[$clientId]['name'] ?? 'Someone'),
            'call_id' => $callId,
        ];
        if ($action === 'move') {
            // A one-to-one call moves into a group chat: both people must belong
            // to that group, and the other side follows them there.
            $moveTo = (int)($data['conversation_id'] ?? 0);
            $inGroup = $moveTo > 0 && ws_db(function (PDO $pdo) use ($moveTo, $userId, $to): bool {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND user_id IN (?, ?)');
                $stmt->execute([$moveTo, $userId, $to]);
                return (int)$stmt->fetchColumn() === 2;
            });
            if (!$inGroup) return;
            $outgoing['conversation_id'] = $moveTo;
            $outgoing['media'] = ($data['media'] ?? '') === 'audio' ? 'audio' : 'video';
        }
        if ($action === 'invite' || $action === 'accept') {
            $outgoing['media'] = ($data['media'] ?? '') === 'audio' ? 'audio' : 'video';
            $outgoing['sdp'] = is_string($data['sdp'] ?? null) ? substr($data['sdp'], 0, 40000) : '';
            // Remember the call so its outcome can be written into the chat
            // when it finishes. The entry is created on invite and removed by
            // the first decline/end, so both sides cannot log the same call.
            if ($action === 'invite') {
                $calls[$callId] = [
                    'caller' => $userId,
                    'callee' => $to,
                    'media' => $outgoing['media'],
                    'started_at' => microtime(true),
                    'answered_at' => 0.0,
                ];
                foreach ($calls as $trackedId => $tracked) {
                    if (microtime(true) - (float)$tracked['started_at'] > 7200) unset($calls[$trackedId]);
                }
            } elseif ($action === 'accept' && isset($calls[$callId]) && (float)$calls[$callId]['answered_at'] === 0.0) {
                $calls[$callId]['answered_at'] = microtime(true);
            }
        } elseif (($action === 'decline' || $action === 'end') && isset($calls[$callId])) {
            $tracked = $calls[$callId];
            unset($calls[$callId]);
            $endedAt = microtime(true);
            if ($tracked['answered_at'] > 0) {
                $status = 'answered';
            } elseif ($action === 'decline') {
                $status = 'declined';
            } else {
                // The caller hung up while it was still ringing.
                $status = (int)$tracked['caller'] === $userId ? 'cancelled' : 'missed';
            }
            ws_record_call($clients, $tracked, $status, $endedAt);
        }
        if ($action === 'signal') {
            $candidate = is_array($data['payload'] ?? null) ? $data['payload'] : [];
            $outgoing['payload'] = [
                'candidate' => is_string($candidate['candidate'] ?? null) ? substr($candidate['candidate'], 0, 2000) : '',
                'sdpMid' => is_string($candidate['sdpMid'] ?? null) ? substr($candidate['sdpMid'], 0, 64) : null,
                'sdpMLineIndex' => isset($candidate['sdpMLineIndex']) ? (int)$candidate['sdpMLineIndex'] : null,
            ];
            if ($outgoing['payload']['candidate'] === '') return;
        }
        // Quiet the other tabs. One answer is enough, a decline ends the ring
        // everywhere, and a call that ends should stop ringing on every tab.
        $quiet = null;
        $quietUserId = 0;
        if ($action === 'accept') {
            $quiet = ['type' => 'call', 'action' => 'answered_elsewhere', 'call_id' => $callId];
            $quietUserId = $userId;
        } elseif ($action === 'decline') {
            $quiet = ['type' => 'call', 'action' => 'declined_elsewhere', 'call_id' => $callId];
            $quietUserId = $userId;
        } elseif ($action === 'end') {
            $quiet = ['type' => 'call', 'action' => 'ended_elsewhere', 'call_id' => $callId];
            $quietUserId = $to;
        }
        if ($quiet !== null) {
            foreach ($clients as $otherId => $other) {
                if ($otherId === $clientId) continue;
                if ((int)($other['user_id'] ?? 0) === $quietUserId) ws_send($clients, $otherId, $quiet);
            }
        }

        foreach ($clients as $otherId => $other) {
            if ((int)($other['user_id'] ?? 0) === $to) {
                ws_send($clients, $otherId, $outgoing);
            }
        }
        ws_log("call {$action} {$callId} from {$userId} to {$to}");
        return;
    }

    if ($type === 'typing') {
        $conversationId = (int)($data['conversation_id'] ?? 0);
        if ($conversationId > 0) {
            if (!ws_db(fn(PDO $pdo) => is_project_room_member($pdo, $conversationId, $userId))) return;
            $memberIds = ws_room_member_ids($conversationId);
            foreach ($clients as $otherId => $other) {
                $otherUserId = (int)($other['user_id'] ?? 0);
                if ($otherUserId !== $userId && in_array($otherUserId, $memberIds, true)) {
                    ws_send($clients, $otherId, [
                        'type' => 'typing',
                        'conversation_id' => $conversationId,
                        'from' => $userId,
                        'name' => $clients[$clientId]['name'] ?? 'Someone',
                    ]);
                }
            }
            return;
        }
        $peerId = (int)($data['peer_id'] ?? 0);
        foreach ($clients as $otherId => $other) {
            if ((int)($other['user_id'] ?? 0) === $peerId) {
                ws_send($clients, $otherId, ['type' => 'typing', 'from' => $userId]);
            }
        }
    }
}

/**
 * Write a finished call into the chat of both participants and deliver the new
 * message to whichever of them is connected right now.
 */
function ws_record_call(array &$clients, array $call, string $status, float $endedAt): void
{
    $seconds = $status === 'answered' && (float)$call['answered_at'] > 0
        ? (int)round($endedAt - (float)$call['answered_at'])
        : 0;
    $message = ws_db(function (PDO $pdo) use ($call, $status, $seconds) {
        return record_call_log($pdo, (int)$call['caller'], (int)$call['callee'], [
            'media' => (string)$call['media'],
            'status' => $status,
            'seconds' => $seconds,
        ]);
    });
    if (!$message) {
        ws_log("call {$call['caller']}→{$call['callee']} {$status}: chat entry not written");
        return;
    }
    $outgoing = ['type' => 'message', 'message' => $message, 'client_id' => null];
    foreach ($clients as $otherId => $other) {
        if (in_array((int)($other['user_id'] ?? 0), [(int)$call['caller'], (int)$call['callee']], true)) {
            ws_send($clients, $otherId, $outgoing);
        }
    }
    ws_log("call {$call['caller']}→{$call['callee']} {$status} ({$seconds}s) logged as message {$message['id']}");
}

/* ---------- main loop ---------- */

$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Could not start the WebSocket server on {$host}:{$port} — {$errstr} ({$errno}).\n");
    exit(1);
}
stream_set_blocking($server, false);
ws_log("Koodbook WebSocket server listening on ws://{$host}:{$port}");

$clients = [];
// Live calls by call_id, so an accepted call can report its duration.
$calls = [];
// Live group calls: conversation id => [user id => name]. Read by ws_close().
$roomCalls = [];
// Who started each live group call, when, and how many people joined.
$roomCallInfo = [];
// Members already told about a running group call: conversation id => user id.
$roomCallNotified = [];
$lastSweep = time();

while (true) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 1) === false) {
        continue;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            while (($newSocket = @stream_socket_accept($server, 0)) !== false) {
                stream_set_blocking($newSocket, false);
                $clients[(int)$newSocket] = [
                    'socket' => $newSocket,
                    'buffer' => '',
                    'handshaked' => false,
                    'user_id' => 0,
                    'post_id' => 0,
                    'room_call' => 0,
                    'last_typing' => 0,
                    'last_seen' => time(),
                ];
            }
            continue;
        }

        $clientId = (int)$socket;
        if (!isset($clients[$clientId])) continue;

        $chunk = @fread($socket, 8192);
        if ($chunk === '' || $chunk === false) {
            if (feof($socket)) ws_close($clients, $clientId);
            continue;
        }
        $clients[$clientId]['buffer'] .= $chunk;
        $clients[$clientId]['last_seen'] = time();

        if (!$clients[$clientId]['handshaked']) {
            if (strlen($clients[$clientId]['buffer']) > 16384) {
                ws_close($clients, $clientId);
                continue;
            }
            $headerEnd = strpos($clients[$clientId]['buffer'], "\r\n\r\n");
            if ($headerEnd === false) continue;
            $request = substr($clients[$clientId]['buffer'], 0, $headerEnd + 4);
            $clients[$clientId]['buffer'] = substr($clients[$clientId]['buffer'], $headerEnd + 4);
            $response = ws_handshake($request);
            if ($response === null) {
                @fwrite($socket, "HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n");
                ws_close($clients, $clientId);
                continue;
            }
            @fwrite($socket, $response);
            $clients[$clientId]['handshaked'] = true;
        }

        $consumed = 0;
        while (isset($clients[$clientId]) && ($frame = ws_read_frame($clients[$clientId]['buffer'], $consumed)) !== null) {
            $clients[$clientId]['buffer'] = substr($clients[$clientId]['buffer'], $consumed);
            $opcode = $frame['opcode'];
            if ($opcode === 0x8) {
                ws_close($clients, $clientId);
                break;
            }
            if ($opcode === 0x9) {
                @fwrite($clients[$clientId]['socket'], ws_frame($frame['payload'], 0xA));
                continue;
            }
            if ($opcode !== 0x1) continue;
            if (strlen($frame['payload']) > WS_MAX_MESSAGE_BYTES) {
                ws_close($clients, $clientId);
                break;
            }
            try {
                ws_handle($clients, $clientId, $frame['payload'], $calls);
            } catch (Throwable $e) {
                ws_log('handler error: ' . $e->getMessage());
            }
        }
    }

    if (time() - $lastSweep >= 30) {
        foreach ($clients as $clientId => $client) {
            if (time() - $client['last_seen'] > 120) {
                ws_close($clients, $clientId);
            } elseif ($client['handshaked']) {
                @fwrite($client['socket'], ws_frame('', 0x9));
            }
        }
        $lastSweep = time();
    }
}
