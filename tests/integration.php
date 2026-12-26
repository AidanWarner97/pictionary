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
    if ($response === false) {
        throw new RuntimeException(curl_error($curl));
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($status !== $expected) {
        throw new RuntimeException("Expected HTTP $expected, got $status: $response");
    }
    return json_decode($response, true, 32, JSON_THROW_ON_ERROR);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$turn = 0;
function action(string $action, string $code, string $token = '', array $data = [], int $status = 200): array
{
    global $turn;
    $result = callApi(['action' => $action, 'code' => $code, 'turn' => $turn] + $data, $token, $status);
    if ($action === 'next' && $status === 200) {
        $turn++;
    }
    return $result;
}

$room = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'manual', 'seconds' => 60, 'turns' => 1]);
$code = $room['code'];
$host = $room['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('add', $code, $host, ['name' => 'Tablet']);
action('restart', $code, $host, [], 403);
action('start', $code, $guest, [], 403);
action('start', $code, $host);
action('join', $code, '', ['name' => 'Late'], 403);
$state = action('state', $code, $host);
check($state['phase'] === 'choosing' && $state['isDrawer'], 'Host should choose first.');
action('choose', $code, $host, ['answer' => 'Rainbow']);
$public = action('state', $code);
$private = action('state', $code, $host);
check($public['answer'] === null && $private['answer'] === 'Rainbow', 'The answer must be private.');
check($public['remaining'] === null && $public['mode'] === 'manual', 'Manual mode must have no timer.');
action('guess', $code, $guest, ['guess' => 'Rainbow'], 403);
$stroke = ['color' => '#123456', 'width' => 5, 'points' => [[0, 0], [1, 1]]];
action('stroke', $code, $guest, ['stroke' => $stroke], 403);
action('stroke', $code, $host, ['stroke' => $stroke]);
$drawing = action('state', $code);
check(count($drawing['strokes']) === 1 && $drawing['strokes'][0]['data'] === $stroke, 'The display must receive strokes.');
$cursor = $drawing['strokes'][0]['id'];
$delta = action('state', $code, '', ['canvasVersion' => $drawing['canvasVersion'], 'strokeCursor' => $cursor]);
check(count($delta['strokes']) === 0, 'Unchanged strokes must not be sent again.');
action('clear', $code, $host);
$cleared = action('state', $code, '', ['canvasVersion' => $drawing['canvasVersion'], 'strokeCursor' => $cursor]);
check($cleared['canvasVersion'] !== $drawing['canvasVersion'] && $cleared['strokes'] === [], 'Clear must reset remote canvases.');
$guestId = $public['players'][1]['id'];
action('correct', $code, $host, ['playerId' => $public['players'][0]['id']], 400);
action('correct', $code, $host, ['playerId' => $guestId]);
$between = action('state', $code);
check($between['phase'] === 'between' && $between['answer'] === 'Rainbow' && $between['players'][1]['score'] === 1, 'Manual scoring or answer reveal failed.');
action('correct', $code, $host, ['playerId' => $guestId], 403);
action('next', $code, $host);
callApi(['action' => 'giveup', 'code' => $code, 'turn' => 0], $host, 409);
action('choose', $code, $guest, ['answer' => 'Banana']);
action('giveup', $code, $host);
$between = action('state', $code);
check($between['answer'] === 'Banana' && $between['players'][1]['score'] === 1, 'Give up must reveal without awarding points.');
action('next', $code, $host);
action('choose', $code, $host, ['answer' => 'Apple']);
action('stroke', $code, $host, ['stroke' => $stroke]);
action('giveup', $code, $host);
action('next', $code, $host);
$finished = action('state', $code);
check($finished['phase'] === 'finished', 'Game must finish after each player has a turn.');
$turn = $finished['turn'];
action('restart', $code, $guest, [], 403);
action('restart', $code, $host);
$turn++;
$restarted = action('state', $code, $guest, ['canvasVersion' => $finished['canvasVersion'], 'strokeCursor' => 999999]);
check($restarted['phase'] === 'lobby' && $restarted['code'] === $code, 'Restart must return to the same lobby.');
check(array_column($restarted['players'], 'id') === array_column($finished['players'], 'id')
    && array_sum(array_column($restarted['players'], 'score')) === 0, 'Restart must keep players and reset scores.');
check($restarted['myId'] === $guestId && $restarted['answer'] === null && $restarted['strokes'] === []
    && $restarted['canvasVersion'] !== $finished['canvasVersion'], 'Restart must retain player access and clear the previous turn.');
check($restarted['mode'] === 'manual' && $restarted['secondsPerTurn'] === 60
    && $restarted['turnsPerPlayer'] === 1, 'Restart must retain the previous settings.');
action('restart', $code, $host, [], 403);
action('start', $code, $host, ['mode' => null], 400);
action('start', $code, $host, ['seconds' => null], 400);
action('start', $code, $host, ['mode' => 'timed', 'seconds' => 0, 'turns' => 2], 400);
action('start', $code, $host, ['mode' => 'timed', 'seconds' => 600, 'turns' => 2]);
$state = action('state', $code);
$turn = $state['turn'];
check($turn > $finished['turn'] && $state['totalTurns'] === 6 && $state['mode'] === 'timed'
    && $state['secondsPerTurn'] === 600 && $state['turnsPerPlayer'] === 2, 'Changed settings must apply to the next game.');
callApi(['action' => 'choose', 'code' => $code, 'turn' => 0, 'answer' => 'Old turn'], $host, 409);
$expectedDrawers = ['Host', 'Guest', 'Tablet', 'Host', 'Guest', 'Tablet'];
foreach ($expectedDrawers as $index => $expectedDrawer) {
    $state = action('state', $code);
    check($state['phase'] === 'choosing' && $state['drawer'] === $expectedDrawer, 'Restarted game must rotate through all players.');
    check($state['nextDrawer'] === ($expectedDrawers[$index + 1] ?? null), 'Next drawer must reflect the restarted game.');
    action('choose', $code, $expectedDrawer === 'Guest' ? $guest : $host, ['answer' => 'Test']);
    action('giveup', $code, $host);
    action('next', $code, $host);
}
check(action('state', $code)['phase'] === 'finished', 'Restarted game must finish after the updated number of turns.');

$timed = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$turn = 0;
$code = $timed['code'];
$host = $timed['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('start', $code, $host);
action('choose', $code, $host, ['answer' => '  Éléphant  ']);
check(action('guess', $code, $guest, ['guess' => 'wrong'])['correct'] === false, 'Incorrect guess must not end turn.');
check(action('guess', $code, $guest, ['guess' => " éléPHANT "])['correct'] === true, 'Guess matching must ignore case and surrounding whitespace.');
$state = action('state', $code);
check($state['phase'] === 'between' && $state['players'][1]['score'] === 1, 'Correct guess must award exactly one point.');
action('guess', $code, $guest, ['guess' => 'éléphant'], 403);
action('next', $code, $host);
action('choose', $code, $guest, ['answer' => 'Cat']);
action('giveup', $code, $host);
action('next', $code, $host);
check(action('state', $code)['phase'] === 'finished', 'Timed game must finish.');

$timed = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 1, 'turns' => 1]);
$turn = 0;
$code = $timed['code'];
$host = $timed['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('start', $code, $host);
action('choose', $code, $host, ['answer' => 'Moon']);
sleep(2);
$state = action('state', $code);
check($state['phase'] === 'between' && $state['answer'] === 'Moon' && $state['players'][1]['score'] === 0, 'Expired turn must reveal without points.');
action('guess', $code, $guest, ['guess' => 'Moon'], 403);

$timed = callApi(['action' => 'create', 'name' => 'Host', 'mode' => 'timed', 'seconds' => 30, 'turns' => 1]);
$turn = 0;
$code = $timed['code'];
$host = $timed['token'];
$guest = action('join', $code, '', ['name' => 'Guest'])['token'];
action('start', $code, $host);
action('choose', $code, $host, ['answer' => 'Sun']);
$guestId = action('state', $code)['players'][1]['id'];
$requests = [
    [['action' => 'guess', 'code' => $code, 'turn' => 0, 'guess' => 'Sun'], $guest],
    [['action' => 'correct', 'code' => $code, 'turn' => 0, 'playerId' => $guestId], $host],
];
$multi = curl_multi_init();
$handles = [];
foreach ($requests as [$body, $token]) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Game-Token: ' . $token],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_multi_add_handle($multi, $curl);
    $handles[] = $curl;
}
do {
    $status = curl_multi_exec($multi, $active);
    if ($active) {
        curl_multi_select($multi, 1);
    }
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
$state = action('state', $code);
check($state['players'][1]['score'] === 1 && $state['phase'] === 'between', 'Concurrent actions must award only one point.');

echo "Integration tests passed.\n";
