<?php

/*
| Fake miner device API. LOCAL DEVELOPMENT ONLY.
|
| Run:  php -S 0.0.0.0:9000 fake-device/server.php   (Docker service "fake-device",
|       one server per port 9000-9009)
|
| GET /status answers depending on the port the request arrives on:
|
|   9000        always "online"   (seeded miner 1)
|   9001        always "offline"  (seeded miner 2)
|   9002-9009   a random behaviour from the list below, so the polling job's
|               failure handling can be seen
|
| Force one behaviour on any port with ?mode=<name>, e.g. /status?mode=timeout
|
|   online / offline   valid answer
|   timeout            sleeps 7s (the poll gives up after 5s)
|   error              HTTP 500
|   broken_json        invalid JSON
|   missing_status     valid JSON without "status"
|   unknown_status     status the API does not accept
*/

$behaviours = ['online', 'online', 'offline', 'timeout', 'error', 'broken_json', 'missing_status', 'unknown_status'];

// Ports that always give the same answer, so the demo has one miner that is
// always online and one that is always offline.
$fixedModeByPort = [
    9000 => 'online',
    9001 => 'offline',
];

header('Content-Type: application/json');

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/status') {
    http_response_code(404);
    echo json_encode(['error' => 'not found']);

    return;
}

$port = (int) $_SERVER['SERVER_PORT'];
$requestedMode = $_GET['mode'] ?? null;

if (in_array($requestedMode, $behaviours, true)) {
    $mode = $requestedMode;
} elseif (isset($fixedModeByPort[$port])) {
    $mode = $fixedModeByPort[$port];
} else {
    $mode = $behaviours[array_rand($behaviours)];
}

switch ($mode) {
    case 'online':
    case 'offline':
        echo json_encode(['status' => $mode, 'hashrate_ths' => random_int(90, 110)]);
        break;

    case 'timeout':
        sleep(7);
        echo json_encode(['status' => 'online']);
        break;

    case 'error':
        http_response_code(500);
        echo json_encode(['error' => 'internal device error']);
        break;

    case 'broken_json':
        echo '{"status": "onl';
        break;

    case 'missing_status':
        echo json_encode(['uptime' => 12345]);
        break;

    case 'unknown_status':
        echo json_encode(['status' => 'exploding']);
        break;
}
