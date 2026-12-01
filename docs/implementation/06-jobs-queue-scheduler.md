# 6. Jobs, queues, scheduler, mail, fake device

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

## 6.1 The polling flow

```
cron every minute (prod: * * * * * php artisan schedule:run | Docker: "scheduler" service, schedule:work)
   │  every 5 min, withoutOverlapping, onOneServer
   ▼
miners:poll  (DispatchMinerPolls) : no HTTP calls, finishes in milliseconds
   │  lazyById(100) over miners, select('id') only
   │  PollMinerStatus::dispatch($miner) for each miner
   │  ShouldBeUnique: a miner that already has a job waiting/running is skipped
   ▼
jobs table, queue "polling"
   ▼
"queue-polling" worker  (php artisan queue:listen --queue=polling --sleep=1)
   ▼
PollMinerStatus::handle()  ->  MinerStatusService::poll($miner)
   ▼
online / offline saved   OR   unreachable + line in storage/logs/miners-YYYY-MM-DD.log
```

## 6.2 `App\Console\Commands\DispatchMinerPolls`: `miners:poll`

| Part | Value | Why |
|---|---|---|
| `$signature` | `miners:poll` | Run by the scheduler; also runnable by hand for a demo |
| `CHUNK_SIZE` | 100 | `lazyById(100)` reads 100 rows per query, so memory stays flat for any number of miners |
| Query | `Miner::query()->select('id')` | The job only needs the id; it reloads the full miner when it runs |
| `handle()` | Loop over all miners and call `PollMinerStatus::dispatch($miner)`; count; print `Dispatched polls for N miners (miners with a job already queued are skipped).` | One job per miner |

**Why one job per miner (not one job for all):** a dead device only delays its own job (5s), not the whole fleet; several workers poll in parallel; `ShouldBeUnique` works per miner; one failure can't stop the others.

## 6.3 `App\Jobs\PollMinerStatus`

| Setting | Value | Why |
|---|---|---|
| implements | `ShouldQueue`, `ShouldBeUnique` | Queued; at most one job per miner waiting or running |
| `uniqueId()` | miner id | The unique key |
| `$uniqueFor` | 300 s | Max lock age if a worker dies mid-job (one polling round); normally released when the job ends |
| `$tries` | 1 | No retry: a retry would stack behind the next round; the next round tries again |
| `$timeout` | 10 s | Worker kills the job after 10s; well above the 5s HTTP timeout |
| `$deleteWhenMissingModels` | true | If the miner was deleted before the job ran, the job is dropped quietly instead of failing |
| queue | `polling` | Own queue + own worker, so polling never delays code emails |
| `handle(MinerStatusService)` | `$minerStatusService->poll($this->miner)` | No logic in the job |

Jobs don't pile up while a device is down because of `ShouldBeUnique` (one job per miner), the 5s HTTP timeout, `tries = 1`, and `withoutOverlapping()` / `onOneServer()` on the schedule.

The `ShouldBeUnique` locks are stored in the cache (`CACHE_STORE=database`, table `cache_locks`), which all workers share.

## 6.4 Scheduler: `routes/console.php`

| Schedule | Command | Why |
|---|---|---|
| `everyFiveMinutes()->withoutOverlapping()->onOneServer()` | `miners:poll` | The 5-minute polling round; a slow round never starts twice; with many servers only one dispatches |
| `daily()` | `sanctum:prune-expired --hours=24` | Delete tokens that expired more than 24h ago |

## 6.5 Mail: `App\Mail\PoolChangeCodeMail`

| Setting | Value | Why |
|---|---|---|
| implements | `ShouldQueue`, `ShouldBeEncrypted` | Queued: a slow mail server never blocks the API. Encrypted: the plain code in the queued job is not readable in the `jobs` table |
| queue | `mail` | Handled by the `queue` worker (`queue:listen --queue=mail,default --sleep=1`) |
| `$tries` / `$backoff` / `$timeout` | 3 / [10, 30] s / 30 s | Retries a failed send |
| Data | `customer`, `miner`, `pending` (requested values), `code` | The email repeats the new pool + worker so the owner can spot a request they didn't make |
| Body | `resources/views/mail/pool-change-code.blade.php` (plain text) | Code, expiry time in the app timezone (for example "12:48:09 (Asia/Dubai time)"), warning |
| Locally | `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025` | The emails arrive in Mailpit at `http://localhost:8025` |

## 6.6 Queues and workers (Docker)

| Queue | Jobs | Worker service |
|---|---|---|
| `polling` | `PollMinerStatus` | `queue-polling` (`queue:listen --queue=polling --sleep=1`) |
| `mail` | `PoolChangeCodeMail` | `queue` (`queue:listen --queue=mail,default --sleep=1`) |
| `default` | Anything else | `queue` |

The Docker workers use `queue:listen`, which reloads the code for every job.

## 6.7 Logging

| Channel | File | Content |
|---|---|---|
| `miners` (daily, 14 days) | `storage/logs/miners-YYYY-MM-DD.log` | One line per poll: "Miner poll succeeded" (info: `miner_id`, `url`, `status`) or "Miner poll failed" (warning: `miner_id`, `url`, `reason`, `detail`) |
| default | `storage/logs/laravel.log` | Errors |

Tests send the `miners` channel to a `NullHandler` (`tests/TestCase.php`) so they never write the real log.

## 6.8 Fake device: `fake-device/server.php`

Local stand-in for the miners' device API. Docker service `fake-device`, fixed IP `172.28.0.50`, ports **9000–9009** (one device per port; seeded miners use 9000–9004). `GET /status` answers per port: **9000 always `online`**, **9001 always `offline`**, 9002 to 9009 at random. `?mode=` forces one behaviour on any port:

| Mode | Answer | Expected poll result |
|---|---|---|
| `online` / `offline` | `{"status":"online","hashrate_ths":<90 to 110>}` (or `"offline"`) | saved |
| `timeout` | sleeps 7s | unreachable (5s timeout) |
| `error` | HTTP 500 | unreachable |
| `broken_json` | `{"status": "onl` | unreachable |
| `missing_status` | `{"uptime":12345}` | unreachable |
| `unknown_status` | `{"status":"exploding"}` | unreachable |

The tests use `Http::fake()` instead of the fake device.
