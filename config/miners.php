<?php

return [

    /*
    | Miner status polling (App\Services\MinerStatusService).
    |
    | connect_timeout: max seconds to OPEN the connection to the device.
    |   Hit when the device is off or the IP is wrong (nothing answers).
    | timeout: max seconds for the WHOLE request (connect + send + wait + read).
    |   Hit when the device connects but hangs. It includes connect_timeout,
    |   so the longest a single poll can take is `timeout`, not the sum.
    |
    | Keep timeout well below PollMinerStatus::$timeout (10 s), the hard limit
    | after which the queue worker kills the job.
    */
    'polling' => [
        'connect_timeout' => (float) env('MINER_POLL_CONNECT_TIMEOUT', 3),
        'timeout' => (float) env('MINER_POLL_TIMEOUT', 5),
    ],

    /*
    | Address of the fake miner device (fake-device/server.php).
    | Used only by MinerSeeder so seeded miners point at the fake device.
    | Docker: the fake-device service has the fixed IP 172.28.0.50 and listens
    | on ports 9000–9009; `port` is the first one (each seeded miner takes the next).
    */
    'fake_device' => [
        'ip' => env('FAKE_DEVICE_IP', '127.0.0.1'),
        'port' => (int) env('FAKE_DEVICE_PORT', 9000),
    ],

];
