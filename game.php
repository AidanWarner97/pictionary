<?php
declare(strict_types=1);

function normalizedAnswer(string $answer): string
{
    return mb_strtolower(preg_replace('/^\s+|\s+$/u', '', $answer), 'UTF-8');
}

function currentPlayer(array $room, array $players): ?array
{
    return $players ? $players[(int) $room['turn_index'] % count($players)] : null;
}

function isDrawer(array $room, array $players, ?int $deviceId): bool
{
    $drawer = currentPlayer($room, $players);
    return $drawer && (bool) $drawer['active'] && $deviceId !== null
        && (int) $drawer['device_id'] === $deviceId;
}

function playersOnDevice(array $players, int $deviceId): array
{
    return array_values(array_filter($players, fn ($player) =>
        (bool) $player['active'] && (int) $player['device_id'] === $deviceId));
}

function needsHandover(array $players, ?array $drawer): bool
{
    return $drawer !== null && count(playersOnDevice($players, (int) $drawer['device_id'])) > 1;
}

function nextActiveTurn(array $room, array $players): ?int
{
    $count = count($players);
    if ($count === 0) {
        return null;
    }
    $total = $count * (int) $room['turns_per_player'];
    $index = (int) $room['turn_index'];
    $end = $index - ($index % $total) + $total;
    for ($next = $index + 1; $next < $end; $next++) {
        if ((bool) $players[$next % $count]['active']) {
            return $next;
        }
    }
    return null;
}

function finishTurn(PDO $db, int $roomId, ?int $winnerId = null): void
{
    $stmt = $db->prepare("UPDATE rooms SET phase = 'between', deadline = NULL, handover_pending = 0, handover_seconds = NULL, turn_winner_id = ? WHERE id = ?");
    $stmt->execute([$winnerId, $roomId]);
}

function expireTurn(PDO $db, array &$room): void
{
    if ($room['phase'] === 'drawing' && $room['mode'] === 'timed'
        && $room['deadline'] !== null && strtotime($room['deadline'] . ' UTC') <= time()) {
        finishTurn($db, (int) $room['id']);
        $room['phase'] = 'between';
        $room['deadline'] = null;
    }
}
