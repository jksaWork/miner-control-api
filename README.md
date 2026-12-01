# Miner Control API

A Laravel 12 API for a mining facility. Customers rent mining machines that are installed in the facility. A miner's **pool URL and worker name** decide who gets paid for its work, so only the miner's owner can change them. Each change has to be confirmed with a code sent by email, and it is written to an audit log. A queued job checks the status of every miner every 5 minutes.

| Task part | Where |
|---|---|
| Part 1: Build | This project |
| Part 2: Code review | [`docs/CODE-REVIEW.md`](docs/CODE-REVIEW.md) |
| Part 3: Incident | [`docs/INCIDENT.md`](docs/INCIDENT.md) |

**Stack:** Laravel 12, PHP 8.3, Sanctum, MySQL 8.4, Docker, database queue, Mailpit, Postman. The tests run on SQLite in memory.

---

## Contents

1. [How the system works](#1-how-the-system-works)
2. [Installation with Docker](#2-installation-with-docker)
3. [Trying it](#3-trying-it)
4. [How the requirements are met](#4-how-the-requirements-are-met)
5. [Tests](#5-tests)
6. [Documentation](#6-documentation)
7. [Assumptions](#7-assumptions)
8. [With more time](#8-with-more-time)
9. [AI usage](#9-ai-usage)

---

## 1. How the system works

### Users

| User | Can do |
|---|---|
| **Admin** (facility staff) | Manage customers, register miners, assign miners to customers, read the audit log. Admins can never change a pool URL or worker name |
| **Customer** | See their own miners and change a miner's pool URL and worker name, confirmed with an emailed code |

Admins and customers are separate accounts in separate tables, each with its own login.

### The main flow

```
Admin creates a customer
Admin registers a miner (installed in the facility, no owner yet)
Admin assigns the miner to the customer
Customer changes the miner's pool URL and worker name:
    step 1  request the change      -> 202, a 6-digit code is emailed, nothing changes yet
    step 2  confirm with the code   -> 200, the miner is updated and the change is audited
Every 5 minutes the status of every miner is checked
```

### Changing a pool safely

| Protection | How |
|---|---|
| Owner only | Miners are always loaded through the logged-in customer, so another customer's miner returns `404` |
| Login | Sanctum tokens: a 15-minute access token and a 7-day refresh token |
| Second step | A 6-digit code by email: stored hashed, valid 10 minutes, used once, cancelled after 5 wrong tries |
| Rate limits | 8 calls per minute per customer; new codes limited to 8 per hour and 15 per day (`config/rate_limits.php`) |
| Audit log | Who, which miner, old value, new value, IP and time, saved in the same transaction as the change |

### Status polling

```
every 5 minutes   miners:poll queues one PollMinerStatus job per miner
each job          GET http://{ip}:{port}/status   (3s to connect, 5s in total, no redirects)
valid answer      "online" or "offline" is saved and logged as "Miner poll succeeded"
anything else     timeout, error or broken data: the miner becomes "unreachable" and the reason is logged
```

Only one job per miner can wait or run at a time, so jobs never pile up while a device is down, and broken device data never reaches the database.

### Code layout

```
Route (login + token type + rate limit) -> Form Request (validation) -> Controller -> Service -> Model
                                                                            |
                                                                       API Resource -> JSON
```

All business logic lives in `app/Services`. Controllers only read the input, call one service method and return the response.

---

## 2. Installation with Docker

### Requirements

- Docker Desktop (Windows or macOS) or Docker Engine with Docker Compose (Linux).
- Free ports on your machine: `8000` (API), `8025` (Mailpit), `1025` (Mailpit SMTP), `9000` (fake device), `3307` (MySQL).

PHP, Composer and MySQL are not needed on your machine; they run in the containers.

### Steps

Open a terminal in the project folder and run these commands in order.

**1. Create the environment file**

```bash
cp .env.example .env
```

`.env.example` already has every value the Docker setup needs (database, queue, Mailpit, Dubai timezone). On Linux, add `UID=` and `GID=` with your values from `id -u` and `id -g`, so files created in the containers belong to you.

**2. Build the PHP image**

```bash
docker compose build
```

**3. Install the PHP packages**

```bash
docker compose run --rm --no-deps app composer install
```

**4. Create the application key**

```bash
docker compose run --rm --no-deps app php artisan key:generate
```

**5. Start all services**

```bash
docker compose up -d
```

**6. Create the tables and the demo data**

```bash
docker compose exec app php artisan migrate --seed
```

### Check that it works

| Check | Expected |
|---|---|
| `docker compose ps` | `app`, `queue`, `queue-polling`, `scheduler`, `fake-device`, `mailpit` and `mysql` are up (MySQL healthy) |
| Open `http://localhost:8000/up` | Laravel's "Application up" page |
| Open `http://localhost:8025` | The Mailpit inbox |
| `docker compose exec app php artisan test` | `82 passed` |

### Services

| Service | What it does | Reachable at |
|---|---|---|
| `app` | The API | `http://localhost:8000/api` |
| `queue` | Sends the confirmation-code emails | - |
| `queue-polling` | Runs the miner polling jobs | - |
| `scheduler` | Starts a polling round every 5 minutes | - |
| `fake-device` | Fake miner device API (`172.28.0.50`, ports 9000 to 9009 inside Docker) | `http://localhost:9000/status` |
| `mailpit` | Catches every email the app sends | `http://localhost:8025` |
| `mysql` | MySQL 8.4 | `127.0.0.1:3307`, user `miner`, password `secret` |

### Demo accounts

Password `password` for every account.

| Account | Role | Miners |
|---|---|---|
| `admin@example.com` | Admin | - |
| `alice@example.com` | Customer 1 | Miner 1 (always `online`) and miner 2 (always `offline`) |
| `bob@example.com` | Customer 2 | Miners 3 and 4 (random answers) |
| - | - | Miner 5, not assigned (random answers) |

### Everyday commands

| Task | Command |
|---|---|
| Stop / start | `docker compose down` / `docker compose up -d` |
| Run the tests | `docker compose exec app php artisan test` |
| Code style | `docker compose exec app ./vendor/bin/pint` |
| Run a polling round now | `docker compose exec app php artisan miners:poll` |
| See the polling log (every poll, success and failure) | `docker compose exec app sh -c "tail -n 50 storage/logs/miners-*.log"` |
| Rebuild the database with demo data | `docker compose exec app php artisan migrate:fresh --seed` |

More commands and troubleshooting: [`docs/DEVELOPMENT.md`](docs/DEVELOPMENT.md).

---

## 3. Trying it

Import `docs/postman/miner-control.postman_collection.json` into Postman. It needs no setup: the login requests save the tokens, and the URLs use the demo data.

1. **Admin › Auth › Login**, then **Customer › Login** (logs in as alice).
2. **Customer › My miners** shows alice's miners 1 and 2.
3. **Customer › Request pool change (step 1)** on miner 1 returns `202`.
4. Open Mailpit at `http://localhost:8025` and copy the code from the newest "Confirm your miner pool change" email.
5. **Customer › Confirm pool change (step 2)** with `{"code": "<the code>"}` returns `200` and the miner with its new pool.
6. **Admin › Audit logs › List audit logs** shows the change: who, which miner, old value, new value, IP and time.

Things to try:

- Confirm with a wrong code: `422`.
- Open bob's miner `/customer/miners/3` as alice: `404`.
- Call an admin route with alice's token: `403`.
- Send the request step 9 times in a minute: `429`.
- Run `docker compose exec app php artisan miners:poll`, then list the miners as admin: miner 1 stays `online`, miner 2 stays `offline`, and miners 3 to 5 change between `online`, `offline` and `unreachable`, because the fake device answers them at random.

Every endpoint, with requests, responses and errors, is in [`docs/API.md`](docs/API.md). Dates are returned in Dubai time, for example `2026-12-01T12:37:43+04:00`.

---

## 4. How the requirements are met

| Requirement | Implementation |
|---|---|
| User and Miner models | `Customer` (the brief's User) has many `Miner`; a miner has `ip`, `port`, `pool_url`, `worker_name`, `status`. Admins are a separate `Admin` model |
| Only the owner changes pool and worker | Miners are always loaded through `$customer->miners()`; another customer's miner returns `404`. Admins can't set these fields at all |
| Audit log: who, miner, old, new, IP, time | `miner_audit_logs` (`actor_type` + `actor_id`, `miner_id`, `old_values`, `new_values`, `ip`, `created_at`), written in the same transaction as the change |
| Authentication | Sanctum: a 15-minute access token and a 7-day refresh token, separate for admins and customers |
| Rate limiting | Login, refresh and the pool change are limited; new codes are capped at 8 per hour and 15 per day. All limits are in `config/rate_limits.php` |
| Second confirmation step | A 6-digit code sent by email: hashed, valid 10 minutes, single use, cancelled after 5 wrong tries |
| Job every 5 minutes | `miners:poll` queues one `PollMinerStatus` job per miner |
| Fake device that times out and sends broken data | `fake-device/server.php` |
| No pile-up while a device is down | One job per miner (`ShouldBeUnique`), a 5-second HTTP timeout, no retries |
| Never save broken data | Only `online` or `offline` from a valid answer is saved; anything else becomes `unreachable` |
| Tests for ownership and job failures | `tests/Feature/Customer/PoolChangeOwnershipTest.php` and `tests/Feature/Jobs/PollMinerStatusTest.php`, plus 6 more test files (82 tests) |

The reasons behind these choices are in the [PRD](docs/PRD.md#4-design-decisions).

---

## 5. Tests

**82 tests, all passing (417 assertions).** Run them with `docker compose exec app php artisan test`.

- **Ownership (required by the task):** another customer can never see or change a miner, even with the right code.
- **Polling job failures (required by the task):** timeouts, HTTP errors and broken data always end as `unreachable`, nothing broken is saved, and jobs never pile up.
- **Also covered:** logins and tokens, the two-step pool change, rate limits, customer and miner management, assignment and the audit log.
- **End to end:** the full flow was also run on MySQL with the fake device, 19 of 19 steps passed.

Full test page, with every scenario and its result: [`docs/implementation/08-tests.md`](docs/implementation/08-tests.md).

---

## 6. Documentation

| Document | Contents |
|---|---|
| [PRD](docs/PRD.md) | The problem, the requirements, what is not built, design decisions |
| [Implementation plan](docs/IMPLEMENTATION-PLAN.md) | Code rules, structure, polling design, phases, testing approach |
| [API reference](docs/API.md) | Every endpoint with request, response and errors |
| [Development setup](docs/DEVELOPMENT.md) | Docker services, `.env`, demo data, commands, troubleshooting |
| [Implementation docs](docs/implementation/README.md) | Database, routes and security, controllers, requests and resources, services, jobs, models and configuration, tests and results |
| [Postman collection](docs/postman/miner-control.postman_collection.json) | Every request, ready to run against the demo data |
| [Code review](docs/CODE-REVIEW.md) | Part 2 of the task |
| [Incident write-up](docs/INCIDENT.md) | Part 3 of the task |

---

## 7. Assumptions

- The brief's `User` is the `Customer` model here. Admins are a separate model, so an admin account can never be a customer account.
- A miner belongs to at most one customer. Unassigned miners are still polled, because they are physical machines in the facility.
- The device answers `{"status": "online" | "offline"}` at `GET /status`.
- The pool URL format is `stratum+tcp://host:port`. The worker name is letters, numbers, `.`, `_` and `-`, up to 64 characters.
- Emails go to Mailpit locally, so the codes can be read at `http://localhost:8025`.
- The app runs in Dubai time (`APP_TIMEZONE=Asia/Dubai`).

---

## 8. With more time

- An authenticator app (TOTP) as the second factor, and a "your pool was changed" email.
- Polling less often for miners that stay unreachable, and an alert when many go unreachable at once.
- Redis for cache and queue, Supervisor for the workers, Nginx with PHP-FPM.
- An OpenAPI spec, and CI running Pint, the tests and static analysis.

---

## 9. AI usage

I used an AI assistant (Claude Code) on this task. I led it: I set the direction, made every final decision and approved each change before it stayed in the project.

| Area | Who |
|---|---|
| Architecture (layers, Docker services, queues, the two-step pool change) | **Me.** I set the requirements and made every decision |
| Database design (tables, keys, indexes, the audit log) | **Me.** I decided the tables, rules and constraints |
| Business logic (ownership, confirmation code, rate limits, polling rules) | **Me.** I decided every rule |
| Test scenarios (what must be proven for ownership and polling failures) | **Me.** I decided what had to be proven |
| Writing the code | The assistant, to my decisions and my code style rules |
| Writing the tests | The assistant, from the scenarios I approved |
| Writing the docs | The assistant, from the code as built, reviewed by me |

Decisions I drove:

- separate `Admin` and `Customer` models and tables, with no shared users table,
- admins never write pool data; only the owner can change it, with an emailed code,
- one queued job per miner (`ShouldBeUnique`), so a dead device can't hold up the rest,
- one Dockerfile and one `docker-compose.yml` in the project root, with Mailpit for email,
- the app timezone (Asia/Dubai), and limits and timeouts read from config instead of hard-coded,
- a fake device with one always-online miner, one always-offline miner and the rest random,
- one log line for every poll, successful or failed,
- higher rate limits and polling timeouts after testing them live,
- step-by-step, readable code: full service names, named variables, no nested one-liners.

How I kept control of the output:

- I reviewed the code and rejected what didn't meet my standard (unclear controllers, hard-coded values, docs that didn't match the code, a stack trace in the `429` response),
- I tested the API myself in Postman and Mailpit and had issues fixed (wrong miner IP, timezone of dates, the confirm URL in Postman),
- every change was checked by running the full test suite and the API end to end.
#   m i n e r - c o n t r o l - a p i  
 #   m i n e r - c o n t r o l - a p i  
 