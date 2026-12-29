<?php
declare(strict_types=1);
require __DIR__ . '/game.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail(int $status, string $message, ?string $code = null): never
{
    http_response_code($status);
    echo json_encode(['error' => $message, 'code' => $code], JSON_THROW_ON_ERROR);
    exit;
}

function text(mixed $value, int $max): string
{
    if (!is_string($value)) {
        fail(400, 'Invalid text.');
    }
    $value = trim($value);
    if ($value === '' || mb_strlen($value, 'UTF-8') > $max || preg_match('/[\x00-\x1f\x7f]/u', $value)) {
        fail(400, 'Please enter valid text.');
    }
    return $value;
}

function number(mixed $value, int $min, int $max): int
{
    if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < $min || (int) $value > $max) {
        fail(400, 'Invalid number.');
    }
    return (int) $value;
}

function secret(): string
{
    return bin2hex(random_bytes(32));
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST'
        || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        fail(405, 'Use a JSON POST request.');
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 50000) {
        fail(413, 'Request is too large.');
    }
    $input = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        fail(400, 'Invalid request.');
    }
    $configPath = getenv('PICTIONARY_CONFIG');
    if (!$configPath || !is_file($configPath)) {
        throw new RuntimeException('PICTIONARY_CONFIG must point to a configuration file outside the web root.');
    }
    $config = require $configPath;
    $db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("SET time_zone = '+00:00'");
    $action = $input['action'] ?? '';
    $token = $_SERVER['HTTP_X_GAME_TOKEN'] ?? '';
    if (!is_string($action) || !is_string($token)) {
        fail(400, 'Invalid request.');
    }

    if (in_array($action, ['create', 'join', 'guess', 'state'], true)) {
        $bucket = intdiv(time(), 60);
        $key = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . ':' . $action);
        $limit = match ($action) {
            'state' => 5000,
            'guess' => 120,
            default => 30,
        };
        $stmt = $db->prepare('INSERT INTO rate_limits (client_key, bucket, attempts) VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE attempts = attempts + 1');
        $stmt->execute([$key, $bucket]);
        $stmt = $db->prepare('SELECT attempts FROM rate_limits WHERE client_key = ? AND bucket = ?');
        $stmt->execute([$key, $bucket]);
        if ((int) $stmt->fetchColumn() > $limit) {
            fail(429, 'Too many requests. Please try again in a minute.');
        }
        if (random_int(1, 100) === 1) {
            $db->prepare('DELETE FROM rate_limits WHERE bucket < ?')->execute([$bucket - 5]);
        }
    }

    if ($action === 'create' || random_int(1, 100) === 1) {
        $db->exec('DELETE FROM rooms WHERE last_active_at < UTC_TIMESTAMP() - INTERVAL 7 DAY LIMIT 25');
    }

    if ($action === 'create') {
        $name = text($input['name'] ?? null, 60);
        $mode = $input['mode'] ?? '';
        if (!in_array($mode, ['timed', 'manual'], true)) {
            fail(400, 'Invalid game mode.');
        }
        $seconds = number($input['seconds'] ?? null, 1, 3600);
        $turns = number($input['turns'] ?? null, 1, 50);
        $hostToken = secret();
        $code = strtoupper(bin2hex(random_bytes(4)));
        $db->beginTransaction();
        $stmt = $db->prepare('INSERT INTO rooms (code, host_token, mode, seconds_per_turn, turns_per_player) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$code, hash('sha256', $hostToken), $mode, $seconds, $turns]);
        $roomId = (int) $db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO devices (room_id, token) VALUES (?, ?)');
        $stmt->execute([$roomId, hash('sha256', $hostToken)]);
        $deviceId = (int) $db->lastInsertId();
        $stmt = $db->prepare('INSERT INTO players (room_id, name, token, device_id) VALUES (?, ?, ?, ?)');
        $stmt->execute([$roomId, $name, null, $deviceId]);
        $db->commit();
        echo json_encode(['code' => $code, 'token' => $hostToken], JSON_THROW_ON_ERROR);
        exit;
    }

    $code = strtoupper(text($input['code'] ?? null, 8));
    if (!preg_match('/^[A-F0-9]{8}$/', $code)) {
        fail(400, 'Invalid room code.');
    }
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT *, last_active_at <= UTC_TIMESTAMP() - INTERVAL 1 MINUTE AS needs_touch
        FROM rooms WHERE code = ? AND last_active_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY FOR UPDATE');
    $stmt->execute([$code]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        fail(404, 'Room not found or expired. Please create or join another room.', 'ROOM_NOT_FOUND');
    }
    if ($room['needs_touch']) {
        $db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$room['id']]);
    }
    expireTurn($db, $room);
    $stmt = $db->prepare('SELECT * FROM players WHERE room_id = ? ORDER BY id');
    $stmt->execute([$room['id']]);
    $playersById = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $hostPlayerId = isset($playersById[0]) ? (int) $playersById[0]['id'] : null;
    $activePlayers = array_values(array_filter($playersById, fn ($player) => (bool) $player['active']));
    $players = $playersById;
    usort($players, function ($a, $b) {
        if ($a['turn_order'] === null && $b['turn_order'] === null) {
            return (int) $a['id'] <=> (int) $b['id'];
        }
        if ($a['turn_order'] === null) return 1;
        if ($b['turn_order'] === null) return -1;
        return (int) $a['turn_order'] <=> (int) $b['turn_order'];
    });
    $host = $token !== '' && hash_equals($room['host_token'], hash('sha256', $token));
    $deviceId = null;
    if ($token !== '') {
        $stmt = $db->prepare('SELECT id FROM devices WHERE room_id = ? AND token = ?');
        $stmt->execute([$room['id'], hash('sha256', $token)]);
        $device = $stmt->fetchColumn();
        $deviceId = $device === false ? null : (int) $device;
    }
    $devicePlayers = $deviceId === null ? [] : playersOnDevice($players, $deviceId);
    $drawerDevice = isDrawer($room, $players, $deviceId);
    $drawer = $drawerDevice && !(bool) $room['handover_pending'];
    if ($action === 'state' && $token !== '' && !$host && !$devicePlayers) {
        fail(403, 'Your players were removed from the room or moved to another device.', 'PLAYER_REMOVED');
    }

    if (in_array($action, ['start', 'restart', 'ready', 'choose', 'guess', 'correct', 'giveup', 'next', 'stroke', 'clear'], true)
        && number($input['turn'] ?? null, 0, PHP_INT_MAX) !== (int) $room['turn_index']) {
        fail(409, 'The turn has changed. Please try again.');
    }

    if ($action === 'join' || $action === 'add') {
        if ($room['phase'] !== 'lobby' || ($action === 'add' && (!$deviceId || (!$host && !$devicePlayers)))) {
            fail(403, 'Cannot add a player now.');
        }
        if (count($activePlayers) >= 30) {
            fail(400, 'The room is full.');
        }
        $name = text($input['name'] ?? null, 60);
        foreach ($activePlayers as $player) {
            if (normalizedAnswer($player['name']) === normalizedAnswer($name)) {
                fail(400, 'That name is already in use.');
            }
        }
        $newToken = $action === 'join' ? secret() : null;
        if ($newToken !== null) {
            $stmt = $db->prepare('INSERT INTO devices (room_id, token) VALUES (?, ?)');
            $stmt->execute([$room['id'], hash('sha256', $newToken)]);
            $deviceId = (int) $db->lastInsertId();
        }
        $stmt = $db->prepare('INSERT INTO players (room_id, name, token, device_id) VALUES (?, ?, ?, ?)');
        $stmt->execute([$room['id'], $name, $newToken === null ? null : hash('sha256', $newToken), $deviceId]);
        $db->commit();
        echo json_encode(['token' => $newToken], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($action === 'state') {
        $canvasVersion = $room['turn_index'] . ':' . $room['canvas_version'];
        $cursor = ($input['canvasVersion'] ?? '') === $canvasVersion
            ? number($input['strokeCursor'] ?? 0, 0, PHP_INT_MAX) : 0;
        $stmt = $db->prepare('SELECT id, data FROM strokes WHERE room_id = ? AND turn_index = ? AND id > ? ORDER BY id');
        $stmt->execute([$room['id'], $room['turn_index'], $cursor]);
        $strokes = array_map(fn ($row) => [
            'id' => (int) $row['id'], 'data' => json_decode($row['data'], true, 32, JSON_THROW_ON_ERROR),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        $visiblePlayers = array_map(fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'score' => (int) $p['score']], $activePlayers);
        $current = currentPlayer($room, $players);
        $totalTurns = count($players) * (int) $room['turns_per_player'];
        $nextIndex = nextActiveTurn($room, $players);
        $next = $nextIndex === null ? null : $players[$nextIndex % count($players)]['name'];
        $incoming = [];
        $outgoing = [];
        if ($deviceId !== null && ($host || $devicePlayers)) {
            $stmt = $db->prepare('SELECT t.id, t.player_id, t.target_device_id, t.status, p.name, p.device_id
                FROM transfer_requests t JOIN players p ON p.id = t.player_id
                WHERE t.room_id = ? AND (t.target_device_id = ? OR p.device_id = ?)');
            $stmt->execute([$room['id'], $deviceId, $deviceId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $transfer) {
                $entry = ['id' => (int) $transfer['id'], 'playerId' => (int) $transfer['player_id'],
                    'name' => $transfer['name'], 'status' => $transfer['status']];
                if ((int) $transfer['target_device_id'] === $deviceId) {
                    $outgoing[] = $entry;
                } elseif ((int) $transfer['device_id'] === $deviceId && $transfer['status'] === 'pending') {
                    $entry['targetPlayers'] = array_column(playersOnDevice($players, (int) $transfer['target_device_id']), 'name');
                    $incoming[] = $entry;
                }
            }
        }
        $result = [
            'code' => $room['code'], 'phase' => $room['phase'], 'mode' => $room['mode'],
            'players' => $visiblePlayers, 'drawer' => $current['name'] ?? null,
            'drawerId' => isset($current['id']) ? (int) $current['id'] : null,
            'nextDrawer' => $room['phase'] === 'lobby' ? ($activePlayers[0]['name'] ?? null) : $next,
            'turn' => (int) $room['turn_index'], 'totalTurns' => $totalTurns,
            'turnWinnerId' => $room['turn_winner_id'] === null ? null : (int) $room['turn_winner_id'],
            'secondsPerTurn' => (int) $room['seconds_per_turn'], 'turnsPerPlayer' => (int) $room['turns_per_player'],
            'remaining' => $room['handover_seconds'] !== null ? (int) $room['handover_seconds']
                : ($room['deadline'] === null ? null : max(0, strtotime($room['deadline'] . ' UTC') - time())),
            'answer' => ($drawer || in_array($room['phase'], ['between', 'finished'], true)) ? $room['answer'] : null,
            'isHost' => $host, 'isDrawer' => $drawer,
            'needsReady' => $drawerDevice && (bool) $room['handover_pending'],
            'handoverPending' => (bool) $room['handover_pending'],
            'hostPlayerId' => $hostPlayerId,
            'myId' => count($devicePlayers) === 1 ? (int) $devicePlayers[0]['id'] : null,
            'myPlayerIds' => array_map(fn ($player) => (int) $player['id'], $devicePlayers),
            'incomingTransfers' => $incoming, 'outgoingTransfers' => $outgoing,
            'strokes' => $strokes, 'canvasVersion' => $canvasVersion,
            'castAppId' => $host ? ($config['cast_app_id'] ?? '') : '',
        ];
        if ($drawer && $room['phase'] === 'choosing') {
            $words = require __DIR__ . '/words.php';
            shuffle($words);
            $result['suggestions'] = array_slice($words, 0, 3);
        }
        $db->commit();
        echo json_encode($result, JSON_THROW_ON_ERROR);
        exit;
    }

    if ($action === 'transfer_request' && $deviceId !== null && ($host || $devicePlayers)) {
        $playerId = number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        $targetPlayer = null;
        foreach ($activePlayers as $player) {
            if ((int) $player['id'] === $playerId) $targetPlayer = $player;
        }
        if (!$targetPlayer || (int) $targetPlayer['device_id'] === $deviceId) {
            fail(400, 'Choose a player on another device.');
        }
        $stmt = $db->prepare('SELECT id, status FROM transfer_requests WHERE room_id = ? AND player_id = ?');
        $stmt->execute([$room['id'], $playerId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing && $existing['status'] === 'pending') {
            fail(409, 'There is already a pending request for this player.');
        }
        if ($existing) {
            $db->prepare('DELETE FROM transfer_requests WHERE id = ?')->execute([$existing['id']]);
        }
        $db->prepare('INSERT INTO transfer_requests (room_id, player_id, target_device_id) VALUES (?, ?, ?)')
            ->execute([$room['id'], $playerId, $deviceId]);
    } elseif (in_array($action, ['transfer_approve', 'transfer_decline', 'transfer_cancel', 'transfer_dismiss'], true)
        && $deviceId !== null && ($host || $devicePlayers)) {
        $requestId = number($input['requestId'] ?? null, 1, PHP_INT_MAX);
        $stmt = $db->prepare('SELECT t.*, p.device_id AS source_device_id, p.active
            FROM transfer_requests t JOIN players p ON p.id = t.player_id WHERE t.id = ? AND t.room_id = ?');
        $stmt->execute([$requestId, $room['id']]);
        $transfer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$transfer || !(bool) $transfer['active']) {
            fail(404, 'Transfer request not found.');
        }
        $isSource = (int) $transfer['source_device_id'] === $deviceId;
        $isTarget = (int) $transfer['target_device_id'] === $deviceId;
        if ($action === 'transfer_cancel' && $isTarget && $transfer['status'] === 'pending'
            || $action === 'transfer_dismiss' && $isTarget && $transfer['status'] !== 'pending') {
            $db->prepare('DELETE FROM transfer_requests WHERE id = ?')->execute([$requestId]);
        } elseif ($action === 'transfer_decline' && $isSource && $transfer['status'] === 'pending') {
            $db->prepare("UPDATE transfer_requests SET status = 'declined' WHERE id = ?")->execute([$requestId]);
        } elseif ($action === 'transfer_approve' && $isSource && $transfer['status'] === 'pending') {
            $targetId = (int) $transfer['target_device_id'];
            $stmt = $db->prepare('SELECT id FROM devices WHERE room_id = ? AND token = ?');
            $stmt->execute([$room['id'], $room['host_token']]);
            $hostDeviceId = (int) $stmt->fetchColumn();
            if ($targetId !== $hostDeviceId && !playersOnDevice($players, $targetId)) {
                fail(409, 'The requesting device no longer has any players.');
            }
            $current = currentPlayer($room, $players);
            $previousCount = $current ? count(playersOnDevice($players, (int) $current['device_id'])) : 0;
            $movingDrawer = $current && (int) $current['id'] === (int) $transfer['player_id'];
            $db->prepare('UPDATE players SET device_id = ? WHERE id = ?')->execute([$targetId, $transfer['player_id']]);
            foreach ($players as &$player) {
                if ((int) $player['id'] === (int) $transfer['player_id']) $player['device_id'] = $targetId;
            }
            unset($player);
            $current = currentPlayer($room, $players);
            $currentCount = $current ? count(playersOnDevice($players, (int) $current['device_id'])) : 0;
            $pending = (bool) $room['handover_pending'];
            if (in_array($room['phase'], ['choosing', 'drawing'], true)) {
                if ($movingDrawer || ($room['phase'] === 'choosing' && ($previousCount > 1) !== ($currentCount > 1))) {
                    $pending = $currentCount > 1;
                }
                $deadline = $room['deadline'];
                $seconds = $room['handover_seconds'];
                if ($room['phase'] === 'drawing' && $room['mode'] === 'timed') {
                    if ($pending && !(bool) $room['handover_pending'] && $deadline !== null) {
                        $seconds = max(0, strtotime($deadline . ' UTC') - time());
                        $deadline = null;
                    } elseif (!$pending && (bool) $room['handover_pending'] && $seconds !== null) {
                        $deadline = gmdate('Y-m-d H:i:s', time() + (int) $seconds);
                        $seconds = null;
                    }
                }
                $db->prepare('UPDATE rooms SET handover_pending = ?, handover_seconds = ?, deadline = ? WHERE id = ?')
                    ->execute([(int) $pending, $seconds, $deadline, $room['id']]);
            }
            $db->prepare("UPDATE transfer_requests SET status = 'approved' WHERE id = ?")->execute([$requestId]);
        } else {
            fail(403, 'This transfer action is not available.');
        }
    } elseif ($action === 'rename' && ($host || $devicePlayers)) {
        $playerId = number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        if (!$host && !in_array($playerId, array_map(fn ($player) => (int) $player['id'], $devicePlayers), true)) {
            fail(403, 'You can only rename players on this device.');
        }
        $name = text($input['name'] ?? null, 60);
        $found = false;
        foreach ($activePlayers as $player) {
            if ((int) $player['id'] === $playerId) {
                $found = true;
            } elseif (normalizedAnswer($player['name']) === normalizedAnswer($name)) {
                fail(400, 'That name is already in use.');
            }
        }
        if (!$found) {
            fail(404, 'Player not found.');
        }
        $db->prepare('UPDATE players SET name = ? WHERE id = ? AND room_id = ?')->execute([$name, $playerId, $room['id']]);
    } elseif ($action === 'kick' && $host) {
        $playerId = number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        if ($playerId === $hostPlayerId) {
            fail(400, 'The host cannot be removed.');
        }
        $found = false;
        foreach ($activePlayers as $player) {
            if ((int) $player['id'] === $playerId) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            fail(404, 'Player not found.');
        }
        $db->prepare('UPDATE players SET active = 0 WHERE id = ? AND room_id = ?')->execute([$playerId, $room['id']]);
        $db->prepare('DELETE FROM transfer_requests WHERE room_id = ? AND player_id = ?')->execute([$room['id'], $playerId]);
        if (in_array($room['phase'], ['choosing', 'drawing', 'between'], true) && count($activePlayers) - 1 < 2) {
            $db->prepare("UPDATE rooms SET phase = 'finished', deadline = NULL, handover_pending = 0, handover_seconds = NULL, turn_winner_id = NULL WHERE id = ?")->execute([$room['id']]);
        } elseif (in_array($room['phase'], ['choosing', 'drawing'], true)
            && (int) currentPlayer($room, $players)['id'] === $playerId) {
            finishTurn($db, (int) $room['id']);
        } elseif ((bool) $room['handover_pending'] && in_array($room['phase'], ['choosing', 'drawing'], true)) {
            $remainingPlayers = array_values(array_filter($players, fn ($player) => (int) $player['id'] !== $playerId));
            $current = currentPlayer($room, $players);
            if ($current && count(playersOnDevice($remainingPlayers, (int) $current['device_id'])) <= 1) {
                $deadline = $room['handover_seconds'] === null ? $room['deadline']
                    : gmdate('Y-m-d H:i:s', time() + (int) $room['handover_seconds']);
                $db->prepare('UPDATE rooms SET handover_pending = 0, handover_seconds = NULL, deadline = ? WHERE id = ?')
                    ->execute([$deadline, $room['id']]);
            }
        }
    } elseif ($action === 'start' && $host && $room['phase'] === 'lobby') {
        if (count($activePlayers) < 2) {
            fail(400, 'At least two players are needed.');
        }
        $mode = array_key_exists('mode', $input) ? $input['mode'] : $room['mode'];
        if (!in_array($mode, ['timed', 'manual'], true)) {
            fail(400, 'Invalid game mode.');
        }
        $seconds = number(array_key_exists('seconds', $input) ? $input['seconds'] : $room['seconds_per_turn'], 1, 3600);
        $turns = number(array_key_exists('turns', $input) ? $input['turns'] : $room['turns_per_player'], 1, 50);
        $db->prepare('DELETE FROM players WHERE room_id = ? AND active = 0')->execute([$room['id']]);
        $totalTurns = count($activePlayers) * $turns;
        $turnIndex = (int) $room['turn_index'];
        // Keep turn IDs increasing while each game starts with the first player.
        $remainder = $turnIndex % $totalTurns;
        if ($remainder !== 0) {
            $turnIndex += $totalTurns - $remainder;
        }
        if ($turnIndex + $totalTurns - 1 > 4294967295) {
            fail(409, 'This room has reached its game limit.');
        }
        shuffle($activePlayers);
        $stmt = $db->prepare('UPDATE players SET turn_order = ? WHERE id = ?');
        foreach ($activePlayers as $order => $player) {
            $stmt->execute([$order, $player['id']]);
        }
        $pending = needsHandover($activePlayers, $activePlayers[0]);
        $db->prepare("UPDATE rooms SET phase = 'choosing', mode = ?, seconds_per_turn = ?, turns_per_player = ?, turn_index = ?, turn_winner_id = NULL, handover_pending = ?, handover_seconds = NULL WHERE id = ?")
            ->execute([$mode, $seconds, $turns, $turnIndex, (int) $pending, $room['id']]);
    } elseif ($action === 'restart' && $host && $room['phase'] === 'finished') {
        if ((int) $room['turn_index'] >= 4294967295) {
            fail(409, 'This room has reached its game limit.');
        }
        $db->prepare('UPDATE players SET score = 0, turn_order = NULL WHERE room_id = ?')->execute([$room['id']]);
        $db->prepare('DELETE FROM players WHERE room_id = ? AND active = 0')->execute([$room['id']]);
        $db->prepare('DELETE FROM strokes WHERE room_id = ?')->execute([$room['id']]);
        $db->prepare("UPDATE rooms SET phase = 'lobby', turn_index = turn_index + 1, answer = NULL, deadline = NULL, turn_winner_id = NULL, handover_pending = 0, handover_seconds = NULL, canvas_version = canvas_version + 1 WHERE id = ?")
            ->execute([$room['id']]);
    } elseif ($action === 'ready' && $drawerDevice && (bool) $room['handover_pending']
        && in_array($room['phase'], ['choosing', 'drawing'], true)) {
        $deadline = $room['handover_seconds'] === null ? $room['deadline']
            : gmdate('Y-m-d H:i:s', time() + (int) $room['handover_seconds']);
        $db->prepare('UPDATE rooms SET handover_pending = 0, handover_seconds = NULL, deadline = ? WHERE id = ?')
            ->execute([$deadline, $room['id']]);
    } elseif ($action === 'choose' && $drawer && $room['phase'] === 'choosing') {
        $answer = text($input['answer'] ?? null, 160);
        $deadline = $room['mode'] === 'timed' ? gmdate('Y-m-d H:i:s', time() + (int) $room['seconds_per_turn']) : null;
        $db->prepare("UPDATE rooms SET phase = 'drawing', answer = ?, deadline = ? WHERE id = ?")->execute([$answer, $deadline, $room['id']]);
    } elseif ($action === 'guess' && $devicePlayers && !$drawerDevice && !(bool) $room['handover_pending']
        && $room['phase'] === 'drawing' && $room['mode'] === 'timed') {
        $playerId = count($devicePlayers) === 1 && !array_key_exists('playerId', $input)
            ? (int) $devicePlayers[0]['id'] : number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        if (!in_array($playerId, array_map(fn ($player) => (int) $player['id'], $devicePlayers), true)) {
            fail(403, 'Choose a player on this device.');
        }
        $guess = text($input['guess'] ?? null, 160);
        $correct = normalizedAnswer($guess) === normalizedAnswer($room['answer']);
        if ($correct) {
            $db->prepare('UPDATE players SET score = score + 1 WHERE id = ?')->execute([$playerId]);
            finishTurn($db, (int) $room['id'], $playerId);
        }
        $db->commit();
        echo json_encode(['correct' => $correct], JSON_THROW_ON_ERROR);
        exit;
    } elseif ($action === 'correct' && ($host || $drawer) && $room['phase'] === 'drawing') {
        $winner = number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        $valid = false;
        foreach ($activePlayers as $player) {
            if ((int) $player['id'] === $winner && (int) $player['id'] !== (int) currentPlayer($room, $players)['id']) {
                $valid = true;
            }
        }
        if (!$valid) {
            fail(400, 'Choose a player other than the drawer.');
        }
        $db->prepare('UPDATE players SET score = score + 1 WHERE id = ?')->execute([$winner]);
        finishTurn($db, (int) $room['id'], $winner);
    } elseif ($action === 'giveup' && $host && in_array($room['phase'], ['drawing', 'choosing'], true)) {
        finishTurn($db, (int) $room['id']);
    } elseif ($action === 'next' && $host && $room['phase'] === 'between') {
        $next = nextActiveTurn($room, $players);
        if ($next === null) {
            $db->prepare("UPDATE rooms SET phase = 'finished' WHERE id = ?")->execute([$room['id']]);
        } else {
            $pending = needsHandover($players, $players[$next % count($players)]);
            $db->prepare("UPDATE rooms SET phase = 'choosing', turn_index = ?, answer = NULL, turn_winner_id = NULL, handover_pending = ?, handover_seconds = NULL WHERE id = ?")
                ->execute([$next, (int) $pending, $room['id']]);
        }
    } elseif ($action === 'stroke' && $drawer && $room['phase'] === 'drawing') {
        $stroke = $input['stroke'] ?? null;
        if (!is_array($stroke) || !isset($stroke['color'], $stroke['width'], $stroke['points'])
            || !is_string($stroke['color']) || !preg_match('/^#[0-9a-f]{6}$/i', $stroke['color'])
            || !is_numeric($stroke['width']) || $stroke['width'] < 1 || $stroke['width'] > 30
            || !is_array($stroke['points']) || !array_is_list($stroke['points'])
            || count($stroke['points']) < 1 || count($stroke['points']) > 200) {
            fail(400, 'Invalid stroke.');
        }
        $type = $stroke['type'] ?? 'brush';
        if (!in_array($type, ['brush', 'fill', 'rectangle', 'ellipse'], true)
            || ($type === 'fill' && count($stroke['points']) !== 1)
            || (in_array($type, ['rectangle', 'ellipse'], true) && count($stroke['points']) !== 2)) {
            fail(400, 'Invalid drawing tool or points.');
        }
        foreach ($stroke['points'] as $point) {
            if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0] ?? null) || !is_numeric($point[1] ?? null)
                || $point[0] < 0 || $point[0] > 1 || $point[1] < 0 || $point[1] > 1) {
                fail(400, 'Invalid stroke point.');
            }
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM strokes WHERE room_id = ? AND turn_index = ?');
        $stmt->execute([$room['id'], $room['turn_index']]);
        if ((int) $stmt->fetchColumn() >= 3000) {
            fail(400, 'Drawing limit reached.');
        }
        $db->prepare('INSERT INTO strokes (room_id, turn_index, data) VALUES (?, ?, ?)')->execute([$room['id'], $room['turn_index'], json_encode($stroke, JSON_THROW_ON_ERROR)]);
    } elseif ($action === 'clear' && $drawer && $room['phase'] === 'drawing') {
        $db->prepare('DELETE FROM strokes WHERE room_id = ? AND turn_index = ?')->execute([$room['id'], $room['turn_index']]);
        $db->prepare('UPDATE rooms SET canvas_version = canvas_version + 1 WHERE id = ?')->execute([$room['id']]);
    } else {
        fail(403, 'This action is not available.');
    }
    $db->commit();
    echo '{"ok":true}';
} catch (JsonException $e) {
    fail(400, 'Invalid JSON.');
} catch (Throwable $e) {
    error_log((string) $e);
    fail(500, 'The server could not complete the request.');
}
