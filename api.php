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
        $stmt = $db->prepare('INSERT INTO players (room_id, name, token) VALUES (?, ?, ?)');
        $stmt->execute([$roomId, $name, null]);
        $db->commit();
        echo json_encode(['code' => $code, 'token' => $hostToken], JSON_THROW_ON_ERROR);
        exit;
    }

    $code = strtoupper(text($input['code'] ?? null, 8));
    if (!preg_match('/^[A-F0-9]{8}$/', $code)) {
        fail(400, 'Invalid room code.');
    }
    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM rooms WHERE code = ? FOR UPDATE');
    $stmt->execute([$code]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        fail(404, 'Room not found.');
    }
    expireTurn($db, $room);
    $stmt = $db->prepare('SELECT * FROM players WHERE room_id = ? ORDER BY id');
    $stmt->execute([$room['id']]);
    $players = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $activePlayers = array_values(array_filter($players, fn ($player) => (bool) $player['active']));
    $host = $token !== '' && hash_equals($room['host_token'], hash('sha256', $token));
    $me = null;
    foreach ($activePlayers as $player) {
        if ($token !== '' && $player['token'] !== null && hash_equals($player['token'], hash('sha256', $token))) {
            $me = $player;
        }
    }
    $drawer = isDrawer($room, $players, $token);
    if ($action === 'state' && $token !== '' && !$host && !$me) {
        fail(403, 'You have been removed from the room.', 'PLAYER_REMOVED');
    }

    if (in_array($action, ['start', 'restart', 'choose', 'guess', 'correct', 'giveup', 'next', 'stroke', 'clear'], true)
        && number($input['turn'] ?? null, 0, PHP_INT_MAX) !== (int) $room['turn_index']) {
        fail(409, 'The turn has changed. Please try again.');
    }

    if ($action === 'join' || $action === 'add') {
        if ($room['phase'] !== 'lobby' || ($action === 'add' && !$host)) {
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
        $stmt = $db->prepare('INSERT INTO players (room_id, name, token) VALUES (?, ?, ?)');
        $stmt->execute([$room['id'], $name, $newToken === null ? null : hash('sha256', $newToken)]);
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
        $result = [
            'code' => $room['code'], 'phase' => $room['phase'], 'mode' => $room['mode'],
            'players' => $visiblePlayers, 'drawer' => $current['name'] ?? null,
            'drawerId' => isset($current['id']) ? (int) $current['id'] : null,
            'nextDrawer' => $room['phase'] === 'lobby' ? ($activePlayers[0]['name'] ?? null) : $next,
            'turn' => (int) $room['turn_index'], 'totalTurns' => $totalTurns,
            'turnWinnerId' => $room['turn_winner_id'] === null ? null : (int) $room['turn_winner_id'],
            'secondsPerTurn' => (int) $room['seconds_per_turn'], 'turnsPerPlayer' => (int) $room['turns_per_player'],
            'remaining' => $room['deadline'] === null ? null : max(0, strtotime($room['deadline'] . ' UTC') - time()),
            'answer' => ($drawer || in_array($room['phase'], ['between', 'finished'], true)) ? $room['answer'] : null,
            'isHost' => $host, 'isDrawer' => $drawer, 'myId' => isset($me['id']) ? (int) $me['id'] : null,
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

    if ($action === 'rename' && ($host || $me)) {
        $playerId = number($input['playerId'] ?? null, 1, PHP_INT_MAX);
        if (!$host && (int) $me['id'] !== $playerId) {
            fail(403, 'You can only rename yourself.');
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
        if ($playerId === (int) $players[0]['id']) {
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
        if (in_array($room['phase'], ['choosing', 'drawing', 'between'], true) && count($activePlayers) - 1 < 2) {
            $db->prepare("UPDATE rooms SET phase = 'finished', deadline = NULL, turn_winner_id = NULL WHERE id = ?")->execute([$room['id']]);
        } elseif (in_array($room['phase'], ['choosing', 'drawing'], true)
            && (int) currentPlayer($room, $players)['id'] === $playerId) {
            finishTurn($db, (int) $room['id']);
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
        $db->prepare("UPDATE rooms SET phase = 'choosing', mode = ?, seconds_per_turn = ?, turns_per_player = ?, turn_index = ?, turn_winner_id = NULL WHERE id = ?")
            ->execute([$mode, $seconds, $turns, $turnIndex, $room['id']]);
    } elseif ($action === 'restart' && $host && $room['phase'] === 'finished') {
        if ((int) $room['turn_index'] >= 4294967295) {
            fail(409, 'This room has reached its game limit.');
        }
        $db->prepare('UPDATE players SET score = 0 WHERE room_id = ?')->execute([$room['id']]);
        $db->prepare('DELETE FROM players WHERE room_id = ? AND active = 0')->execute([$room['id']]);
        $db->prepare('DELETE FROM strokes WHERE room_id = ?')->execute([$room['id']]);
        $db->prepare("UPDATE rooms SET phase = 'lobby', turn_index = turn_index + 1, answer = NULL, deadline = NULL, turn_winner_id = NULL, canvas_version = canvas_version + 1 WHERE id = ?")
            ->execute([$room['id']]);
    } elseif ($action === 'choose' && $drawer && $room['phase'] === 'choosing') {
        $answer = text($input['answer'] ?? null, 160);
        $deadline = $room['mode'] === 'timed' ? gmdate('Y-m-d H:i:s', time() + (int) $room['seconds_per_turn']) : null;
        $db->prepare("UPDATE rooms SET phase = 'drawing', answer = ?, deadline = ? WHERE id = ?")->execute([$answer, $deadline, $room['id']]);
    } elseif ($action === 'guess' && $me && !$drawer && $room['phase'] === 'drawing' && $room['mode'] === 'timed') {
        $guess = text($input['guess'] ?? null, 160);
        $correct = normalizedAnswer($guess) === normalizedAnswer($room['answer']);
        if ($correct) {
            $db->prepare('UPDATE players SET score = score + 1 WHERE id = ?')->execute([$me['id']]);
            finishTurn($db, (int) $room['id'], (int) $me['id']);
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
            $db->prepare("UPDATE rooms SET phase = 'choosing', turn_index = ?, answer = NULL, turn_winner_id = NULL WHERE id = ?")->execute([$next, $room['id']]);
        }
    } elseif ($action === 'stroke' && $drawer && $room['phase'] === 'drawing') {
        $stroke = $input['stroke'] ?? null;
        if (!is_array($stroke) || !isset($stroke['color'], $stroke['width'], $stroke['points'])
            || !is_string($stroke['color']) || !preg_match('/^#[0-9a-f]{6}$/i', $stroke['color'])
            || !is_numeric($stroke['width']) || $stroke['width'] < 1 || $stroke['width'] > 30
            || !is_array($stroke['points']) || count($stroke['points']) < 1 || count($stroke['points']) > 200) {
            fail(400, 'Invalid stroke.');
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
