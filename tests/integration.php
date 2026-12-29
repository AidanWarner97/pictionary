<?php
declare(strict_types=1);

$url = getenv('PICTIONARY_TEST_URL');
if (!$url) {
    fwrite(STDERR, "Set PICTIONARY_TEST_URL to an isolated test server's api.php URL.\n");
    exit(1);
}

function callApi(array $body, string $token = '', int $expected = 200): array
{
    global $url;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Game-Token: ' . $token],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $response = curl_exec($curl);
    if ($response === false) throw new RuntimeException(curl_error($curl));
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status !== $expected) {
        throw new RuntimeException("Expected HTTP $expected, got $status: $response");
    }
    return json_decode($response, true, 32, JSON_THROW_ON_ERROR);
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$turn = 0;
function action(string $action, string $code, string $token = '', array $data = [], int $status = 200): array
{
    global $turn;
    return callApi(['action' => $action, 'code' => $code, 'turn' => $turn] + $data, $token, $status);
}

function state(string $code, string $token = ''): array
{
    global $turn;
    $result = action('state', $code, $token);
    $turn = $result['turn'];
    return $result;
}

function player(array $state, string $name): array
{
    foreach ($state['players'] as $player) {
        if ($player['name'] === $name) return $player;
    }
    throw new RuntimeException("Player $name not found.");
}

function choose(string $code, string $token, string $answer): void
{
    $state = state($code, $token);
    if ($state['needsReady']) action('ready', $code, $token);
    action('choose', $code, $token, ['answer' => $answer]);
}

function drawerToken(array $state, array $tokensByPlayer): string
{
    return $tokensByPlayer[$state['drawerId']];
}

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('add', $code, $host, ['name' => 'Tablet']);
$lobby = state($code);
$hostId = player($lobby, 'Host')['id'];
$guestId = player($lobby, 'Guest')['id'];
$tabletId = player($lobby, 'Tablet')['id'];
$tokens = [$hostId => $host, $guestId => $guest, $tabletId => $host];
action('restart', $code, $host, [], 403);
action('start', $code, $guest, [], 403);
action('start', $code, $host);
action('join', $code, '', ['name' => 'Late'], 403);
$initial = state($code);
$drawer = drawerToken($initial, $tokens);
$otherDevice = $drawer === $host ? $guest : $host;
$private = state($code, $drawer);
if ($private['needsReady']) {
    check(!$private['isDrawer'] && !isset($private['suggestions']), 'Shared-device suggestions must stay hidden before readiness.');
    action('choose', $code, $drawer, ['answer' => 'Rainbow'], 403);
    action('ready', $code, $otherDevice, [], 403);
    action('ready', $code, $drawer);
}
check(isset(state($code, $drawer)['suggestions']), 'The ready drawer must receive suggestions.');
action('choose', $code, $drawer, ['answer' => 'Rainbow']);
$public = state($code);
$private = state($code, $drawer);
check($public['answer'] === null && $private['answer'] === 'Rainbow', 'The answer must be private.');
check($public['remaining'] === null && $public['mode'] === 'manual', 'Manual mode must have no timer.');
action('guess', $code, $otherDevice, ['guess' => 'Rainbow'], 403);
$stroke = ['color' => '#123456', 'width' => 5, 'points' => [[0, 0], [1, 1]]];
action('stroke', $code, $otherDevice, ['stroke' => $stroke], 403);
action('stroke', $code, $drawer, ['stroke' => $stroke]);
$drawing = state($code);
check(count($drawing['strokes']) === 1 && $drawing['strokes'][0]['data'] === $stroke, 'The display must receive strokes.');
$delta = action('state', $code, '', ['canvasVersion' => $drawing['canvasVersion'], 'strokeCursor' => $drawing['strokes'][0]['id']]);
check($delta['strokes'] === [], 'Unchanged strokes must not be sent again.');
foreach ([
    ['type' => 'unknown', 'points' => [[0, 0]]],
    ['type' => 'fill', 'points' => [[0, 0], [1, 1]]],
    ['type' => 'rectangle', 'points' => [[0, 0]]],
    ['type' => 'ellipse', 'points' => [[0, 0], [1, 1], [0.5, 0.5]]],
    ['type' => 'fill', 'points' => ['seed' => [0, 0]]],
] as $invalid) {
    action('stroke', $code, $drawer, ['stroke' => array_replace($stroke, $invalid)], 400);
}
$operations = [
    array_replace($stroke, ['type' => 'rectangle']),
    array_replace($stroke, ['type' => 'ellipse']),
    array_replace($stroke, ['type' => 'fill', 'points' => [[1, 1]]]),
];
foreach ($operations as $operation) {
    action('stroke', $code, $otherDevice, ['stroke' => $operation], 403);
    action('stroke', $code, $drawer, ['stroke' => $operation]);
}
$newDrawing = action('state', $code, '', [
    'canvasVersion' => $drawing['canvasVersion'], 'strokeCursor' => $drawing['strokes'][0]['id'],
]);
check(array_column($newDrawing['strokes'], 'data') === $operations, 'Shapes and fills must arrive in drawing order.');
action('clear', $code, $drawer);
$cleared = action('state', $code, '', ['canvasVersion' => $drawing['canvasVersion'], 'strokeCursor' => $drawing['strokes'][0]['id']]);
check($cleared['canvasVersion'] !== $drawing['canvasVersion'] && $cleared['strokes'] === [], 'Clear must reset remote canvases.');
$winnerId = $initial['drawerId'] === $guestId ? $hostId : $guestId;
action('correct', $code, $host, ['playerId' => $initial['drawerId']], 400);
action('correct', $code, $host, ['playerId' => $winnerId]);
$between = state($code);
check($between['phase'] === 'between' && $between['answer'] === 'Rainbow' && $between['turnWinnerId'] === $winnerId,
    'Manual scoring must reveal the answer and winner.');
action('correct', $code, $host, ['playerId' => $winnerId], 403);
$drawers = [$initial['drawerId']];
while ($between['nextDrawer'] !== null) {
    $nextName = $between['nextDrawer'];
    action('next', $code, $host);
    $next = state($code);
    check($next['drawer'] === $nextName, 'The announced next drawer must draw next.');
    $drawers[] = $next['drawerId'];
    choose($code, drawerToken($next, $tokens), 'Apple');
    action('giveup', $code, $host);
    $between = state($code);
    check($between['turnWinnerId'] === null, 'Giving up must not award a point.');
}
sort($drawers);
$allIds = [$hostId, $guestId, $tabletId];
sort($allIds);
check($drawers === $allIds, 'Each player must draw once in a shuffled game.');
action('next', $code, $host);
$finished = state($code);
check($finished['phase'] === 'finished', 'Game must finish after each player has a turn.');
action('restart', $code, $guest, [], 403);
action('restart', $code, $host);
$restarted = state($code, $guest);
check($restarted['phase'] === 'lobby' && array_sum(array_column($restarted['players'], 'score')) === 0,
    'Restart must keep the room and reset scores.');
check($restarted['myPlayerIds'] === [$guestId] && $restarted['answer'] === null && $restarted['strokes'] === [],
    'Restart must retain device access and clear the previous drawing.');
action('start', $code, $host, ['mode' => null], 400);
action('start', $code, $host, ['seconds' => null], 400);
action('start', $code, $host, ['mode' => 'timed', 'seconds' => 0, 'turns' => 2], 400);
action('start', $code, $host, ['mode' => 'timed', 'seconds' => 600, 'turns' => 2]);
$restartStart = state($code);
check($restartStart['turn'] > $finished['turn'] && $restartStart['totalTurns'] === 6,
    'Restart must use a new turn ID and updated settings.');
callApi(['action' => 'choose', 'code' => $code, 'turn' => $finished['turn'], 'answer' => 'Old'], $host, 409);
$order = [];
for ($i = 0; $i < 6; $i++) {
    $current = state($code);
    $order[] = $current['drawerId'];
    choose($code, drawerToken($current, $tokens), 'Test');
    action('giveup', $code, $host);
    action('next', $code, $host);
}
check(array_slice($order, 0, 3) === array_slice($order, 3), 'The shuffled order must repeat across laps.');
check(state($code)['phase'] === 'finished', 'Restarted game must finish.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
state($code);
action('start', $code, $host);
$current = state($code);
$hostId = player($current, 'Host')['id'];
$guestId = player($current, 'Guest')['id'];
$drawer = $current['drawerId'] === $hostId ? $host : $guest;
$guesser = $drawer === $host ? $guest : $host;
$guesserId = $drawer === $host ? $guestId : $hostId;
choose($code, $drawer, '  Éléphant  ');
check(action('guess', $code, $guesser, ['guess' => 'wrong'])['correct'] === false, 'Incorrect guesses must not end the turn.');
check(action('guess', $code, $guesser, ['guess' => " éléPHANT "])['correct'] === true,
    'Guess matching must ignore case and surrounding whitespace.');
$state = state($code);
check($state['phase'] === 'between' && $state['turnWinnerId'] === $guesserId, 'Correct guess must identify the winner.');
action('guess', $code, $guesser, ['guess' => 'éléphant'], 403);

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 1, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
state($code);
action('start', $code, $host);
$current = state($code);
$drawer = $current['drawerId'] === player($current, 'Host')['id'] ? $host : $guest;
choose($code, $drawer, 'Moon');
sleep(2);
$state = state($code);
check($state['phase'] === 'between' && $state['answer'] === 'Moon' && $state['turnWinnerId'] === null,
    'Expired turns must reveal without awarding a point.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
state($code);
action('start', $code, $host);
$current = state($code);
$hostId = player($current, 'Host')['id'];
$guestId = player($current, 'Guest')['id'];
$drawer = $current['drawerId'] === $hostId ? $host : $guest;
$guesser = $drawer === $host ? $guest : $host;
$winnerId = $drawer === $host ? $guestId : $hostId;
choose($code, $drawer, 'Sun');
$requests = [
    [['action' => 'guess', 'code' => $code, 'turn' => $turn, 'guess' => 'Sun'], $guesser],
    [['action' => 'correct', 'code' => $code, 'turn' => $turn, 'playerId' => $winnerId], $host],
];
$multi = curl_multi_init();
$handles = [];
foreach ($requests as [$body, $token]) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Game-Token: ' . $token],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    curl_multi_add_handle($multi, $curl);
    $handles[] = $curl;
}
do {
    $status = curl_multi_exec($multi, $active);
    if ($active) curl_multi_select($multi, 1);
} while ($active && $status === CURLM_OK);
$statuses = [];
foreach ($handles as $curl) {
    $statuses[] = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_multi_remove_handle($multi, $curl);
    curl_close($curl);
}
curl_multi_close($multi);
sort($statuses);
check($statuses === [200, 403], 'Only one concurrent award should succeed.');
$state = state($code);
check(array_sum(array_column($state['players'], 'score')) === 1 && $state['turnWinnerId'] === $winnerId,
    'Concurrent actions must award only one point.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 2]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('add', $code, $host, ['name' => 'Shared']);
$lobby = state($code);
$hostId = player($lobby, 'Host')['id'];
$guestId = player($lobby, 'Guest')['id'];
$sharedId = player($lobby, 'Shared')['id'];
action('rename', $code, $guest, ['playerId' => $hostId, 'name' => 'Other'], 403);
action('rename', $code, $guest, ['playerId' => $guestId, 'name' => ' HOST '], 400);
action('rename', $code, $guest, ['playerId' => $guestId, 'name' => 'Artist']);
action('rename', $code, $host, ['playerId' => $sharedId, 'name' => 'Tablet']);
action('kick', $code, $guest, ['playerId' => $sharedId], 403);
action('kick', $code, $host, ['playerId' => $hostId], 400);
action('start', $code, $host);
$current = state($code);
$wasDrawer = $current['drawerId'] === $guestId;
action('kick', $code, $host, ['playerId' => $guestId]);
check(action('state', $code, $guest, [], 403)['code'] === 'PLAYER_REMOVED', 'Kicked players must lose access.');
$current = state($code);
if ($wasDrawer) {
    check($current['phase'] === 'between' && $current['turnWinnerId'] === null, 'Kicking the drawer must end the turn.');
    action('next', $code, $host);
}
$order = [];
while (($current = state($code))['phase'] !== 'finished') {
    check($current['phase'] === 'choosing', 'Remaining players must continue in choosing phase.');
    $order[] = $current['drawerId'];
    check($current['drawerId'] !== $guestId, 'A kicked player must not receive a turn.');
    choose($code, $host, 'Word');
    action('giveup', $code, $host);
    action('next', $code, $host);
}
check(count($order) === 4 && array_count_values($order) === [$hostId => 2, $sharedId => 2]
    || count($order) === 4 && array_count_values($order) === [$sharedId => 2, $hostId => 2],
    'Each remaining player must draw twice after a kick.');
action('restart', $code, $host);
state($code);
action('start', $code, $host, ['turns' => 1]);
check(count(state($code)['players']) === 2, 'Restart must discard removed players.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('add', $code, $host, ['name' => 'Host friend']);
action('add', $code, $guest, ['name' => 'Guest friend']);
$lobby = state($code);
$hostIds = [player($lobby, 'Host')['id'], player($lobby, 'Host friend')['id']];
$guestIds = [player($lobby, 'Guest')['id'], player($lobby, 'Guest friend')['id']];
action('transfer_request', $code, $host, ['playerId' => $guestIds[0]]);
$incoming = state($code, $guest)['incomingTransfers'];
check(count($incoming) === 1 && $incoming[0]['playerId'] === $guestIds[0], 'The current device must receive the transfer request.');
$requestId = $incoming[0]['id'];
action('transfer_approve', $code, $host, ['requestId' => $requestId], 403);
action('transfer_cancel', $code, $guest, ['requestId' => $requestId], 403);
action('transfer_cancel', $code, $host, ['requestId' => $requestId]);
check(state($code, $guest)['incomingTransfers'] === [], 'Cancelled requests must leave the current device.');
action('transfer_request', $code, $host, ['playerId' => $guestIds[0]]);
$requestId = state($code, $guest)['incomingTransfers'][0]['id'];
action('transfer_decline', $code, $guest, ['requestId' => $requestId]);
check(state($code, $host)['outgoingTransfers'][0]['status'] === 'declined', 'Declined transfers must be reported.');
action('transfer_dismiss', $code, $host, ['requestId' => $requestId]);
action('start', $code, $host);
$current = state($code);
$drawerOnHost = in_array($current['drawerId'], $hostIds, true);
$source = $drawerOnHost ? $host : $guest;
$target = $drawerOnHost ? $guest : $host;
$before = state($code, $source);
check($before['needsReady'] && !$before['isDrawer'] && !isset($before['suggestions']), 'Every shared device must request a handover.');
action('choose', $code, $source, ['answer' => 'Secret'], 403);
action('ready', $code, $target, [], 403);
action('ready', $code, $source);
check(!state($code, $source)['needsReady'], 'Ready confirmation must survive polling.');
action('choose', $code, $source, ['answer' => 'Secret']);
action('transfer_request', $code, $target, ['playerId' => $current['drawerId']]);
$requestId = state($code, $source)['incomingTransfers'][0]['id'];
action('transfer_approve', $code, $source, ['requestId' => $requestId]);
$moved = state($code, $target);
check($moved['needsReady'] && !$moved['isDrawer'] && $moved['answer'] === null,
    'A transferred drawer must confirm before the word appears on a shared device.');
check(state($code, $source)['answer'] === null, 'The old device must lose drawer access.');
action('stroke', $code, $source, ['stroke' => $stroke], 403);
action('stroke', $code, $target, ['stroke' => $stroke], 403);
action('guess', $code, $source, ['guess' => 'Secret'], 403);
$remaining = $moved['remaining'];
sleep(2);
check(state($code, $target)['remaining'] === $remaining, 'The timer must pause during a drawing handover.');
action('ready', $code, $target);
$ready = state($code, $target);
check($ready['isDrawer'] && $ready['answer'] === 'Secret', 'The approved drawer must regain private access.');
action('stroke', $code, $target, ['stroke' => $stroke]);
$eligible = array_values(array_filter($ready['players'], fn ($p) => $p['id'] !== $ready['drawerId']));
action('correct', $code, $target, ['playerId' => $eligible[0]['id']]);
check(state($code)['turnWinnerId'] === $eligible[0]['id'], 'A moved drawer must still award points.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('add', $code, $guest, ['name' => 'Guest friend']);
$lobby = state($code);
$hostId = player($lobby, 'Host')['id'];
$guestId = player($lobby, 'Guest')['id'];
$friendId = player($lobby, 'Guest friend')['id'];
action('start', $code, $host);
while (($current = state($code))['drawerId'] !== $hostId) {
    action('giveup', $code, $host);
    action('next', $code, $host);
}
choose($code, $host, 'Star');
action('guess', $code, $guest, ['guess' => 'Star'], 400);
action('guess', $code, $guest, ['guess' => 'Star', 'playerId' => $hostId], 403);
check(action('guess', $code, $guest, ['guess' => 'Star', 'playerId' => $friendId])['correct'], 'A shared-device player must be able to guess.');
check(state($code)['turnWinnerId'] === $friendId, 'The selected player must receive the point.');

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
$guestId = player(state($code), 'Guest')['id'];
action('transfer_request', $code, $host, ['playerId' => $guestId]);
$requestId = state($code, $guest)['incomingTransfers'][0]['id'];
action('transfer_approve', $code, $guest, ['requestId' => $requestId]);
check(action('state', $code, $guest, [], 403)['code'] === 'PLAYER_REMOVED',
    'A non-host device must leave when its last player moves.');
check(in_array($guestId, state($code, $host)['myPlayerIds'], true), 'The moved player must belong only to the new device.');

$orders = [];
for ($game = 0; $game < 10; $game++) {
    $room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);
    $code = $room['code'];
    $host = $room['token'];
    foreach (['One', 'Two', 'Three'] as $name) action('add', $code, $host, ['name' => $name]);
    state($code);
    action('start', $code, $host);
    $names = [];
    for ($i = 0; $i < 4; $i++) {
        $names[] = state($code)['drawer'];
        action('giveup', $code, $host);
        action('next', $code, $host);
    }
    $orders[] = implode(',', $names);
}
check(count(array_unique($orders)) > 1, 'Starting games must shuffle the order, rather than always using join order.');

echo "Integration tests passed.\n";
