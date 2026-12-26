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

function isDrawer(array $room, array $players, string $token): bool
{
    $drawer = currentPlayer($room, $players);
    if (!$drawer || $token === '') {
        return false;
    }
    $hash = hash('sha256', $token);
    return ($drawer['token'] !== null && hash_equals($drawer['token'], $hash))
        || ($drawer['token'] === null && hash_equals($room['host_token'], $hash));
}

function finishTurn(PDO $db, int $roomId): void
{
    $stmt = $db->prepare("UPDATE rooms SET phase = 'between', deadline = NULL WHERE id = ?");
    $stmt->execute([$roomId]);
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
