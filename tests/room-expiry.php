<?php
declare(strict_types=1);

$configPath = getenv('PICTIONARY_TEST_CONFIG');
if (!$configPath || !is_file($configPath)) {
    fwrite(STDERR, "Set PICTIONARY_TEST_CONFIG to the isolated test server's configuration file.\n");
    exit(1);
}

require __DIR__ . '/integration.php';

$config = require $configPath;
$db = new PDO($config['dsn'], $config['db_user'], $config['db_password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec("SET time_zone = '+00:00'");

$fixtures = [];
foreach (['active', 'stale', 'expired', 'recent'] as $label) {
    $fixtures[$label] = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);
}
$code = $fixtures['stale']['code'];
$host = $fixtures['stale']['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
$lobby = state($code);
$hostId = player($lobby, 'Host')['id'];
$guestId = player($lobby, 'Guest')['id'];
action('transfer_request', $code, $host, ['playerId' => $guestId]);
action('start', $code, $host);
$current = state($code);
$drawer = $current['drawerId'] === $hostId ? $host : $guest;
choose($code, $drawer, 'Old drawing');
action('stroke', $code, $drawer, ['stroke' => [
    'color' => '#123456', 'width' => 5, 'points' => [[0, 0], [1, 1]],
]]);
$stmt = $db->prepare('SELECT id FROM rooms WHERE code = ?');
$stmt->execute([$code]);
$staleId = (int) $stmt->fetchColumn();
foreach (['devices', 'players', 'transfer_requests', 'strokes'] as $table) {
    check((int) $db->query("SELECT COUNT(*) FROM $table WHERE room_id = $staleId")->fetchColumn() > 0,
        "The stale room must contain $table before cleanup.");
}

$active = $fixtures['active'];
$db->prepare('UPDATE rooms SET created_at = UTC_TIMESTAMP() - INTERVAL 30 DAY,
    last_active_at = UTC_TIMESTAMP() - INTERVAL 7 DAY + INTERVAL 1 MINUTE WHERE code = ?')->execute([$active['code']]);
$activeState = state($active['code']);
$stmt = $db->prepare('SELECT last_active_at >= UTC_TIMESTAMP() - INTERVAL 1 MINUTE FROM rooms WHERE code = ?');
$stmt->execute([$active['code']]);
check((bool) $stmt->fetchColumn(), 'A public TV poll must keep an old room active.');

$db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() - INTERVAL 30 SECOND WHERE code = ?')->execute([$active['code']]);
$timestamp = $db->prepare('SELECT last_active_at FROM rooms WHERE code = ?');
$timestamp->execute([$active['code']]);
$before = $timestamp->fetchColumn();
state($active['code'], $active['token']);
$timestamp->execute([$active['code']]);
check($timestamp->fetchColumn() === $before, 'Frequent polling must not write an activity timestamp every time.');

$db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() - INTERVAL 2 DAY WHERE code = ?')->execute([$active['code']]);
$timestamp->execute([$active['code']]);
$before = $timestamp->fetchColumn();
action('restart', $active['code'], $active['token'], [], 403);
$timestamp->execute([$active['code']]);
check($timestamp->fetchColumn() === $before, 'Rejected requests must not refresh activity.');
action('rename', $active['code'], $active['token'], [
    'playerId' => player($activeState, 'Host')['id'], 'name' => 'Still playing',
]);
$stmt->execute([$active['code']]);
check((bool) $stmt->fetchColumn(), 'Successful player actions must refresh activity.');

$db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() - INTERVAL 7 DAY - INTERVAL 1 MINUTE WHERE code = ?')
    ->execute([$fixtures['expired']['code']]);
$result = action('state', $fixtures['expired']['code'], $fixtures['expired']['token'], [], 404);
check($result['code'] === 'ROOM_NOT_FOUND', 'An expired room must not be revived by reconnecting.');

$db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE code = ?')
    ->execute([$fixtures['stale']['code']]);
$db->prepare('UPDATE rooms SET last_active_at = UTC_TIMESTAMP() - INTERVAL 7 DAY + INTERVAL 1 MINUTE WHERE code = ?')
    ->execute([$fixtures['recent']['code']]);
callApi(['action' => 'create', 'name' => 'Cleanup trigger', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);

foreach (['stale', 'expired'] as $label) {
    $timestamp->execute([$fixtures[$label]['code']]);
    check($timestamp->fetchColumn() === false, 'Cleanup must delete expired rooms.');
}
foreach (['devices', 'players', 'transfer_requests', 'strokes'] as $table) {
    check((int) $db->query("SELECT COUNT(*) FROM $table WHERE room_id = $staleId")->fetchColumn() === 0,
        "Cleanup must cascade to $table.");
}
foreach (['active', 'recent'] as $label) {
    $timestamp->execute([$fixtures[$label]['code']]);
    check($timestamp->fetchColumn() !== false, 'Cleanup must keep rooms active within the last seven days.');
}

echo "Room expiry tests passed.\n";
