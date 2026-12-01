# Implementation plan: Miner Control API

| | |
|---|---|
| Based on | [PRD](PRD.md) |
| Stack | Laravel 12, PHP 8.3, Sanctum, MySQL 8.4, Docker, database queue, Mailpit (local mail), Postman. Tests on SQLite in memory |
| Last updated | 2026-12-01 |

Related: [API reference](API.md), [Implementation docs](implementation/README.md), [Development setup](DEVELOPMENT.md).

---

## 1. Scope

| Area | What it does |
|---|---|
| Admin API | Admin login. Customer management. Miner management. Assigning miners to customers. Audit log |
| Customer API | Customer login. Own miners. Pool change confirmed with an emailed code |
| Miner polling | A job per miner every 5 minutes against the device API, with safe failure handling |

Business flow:

```
Admin creates a customer
Admin registers a miner (installed in the facility, no owner yet)
Admin assigns the miner to the customer
Customer sees the miner and sets the pool and worker (confirmed with an emailed code)
The status of every miner is polled every 5 minutes
```

Security rules:

1. Admins never write `pool_url` or `worker_name`. Only the owner can, through the confirmed flow, so a stolen admin account can't redirect a customer's earnings.
2. Assigning a miner gives the new owner control of its earnings, so every assign and unassign is audited.
3. Reassigning or unassigning a miner cancels its open pool changes, so the old owner's code stops working.

## 2. Code rules

| Layer | Contains | Never contains |
|---|---|---|
| Routes (`routes/api.php`) | URLs, middleware, groups | Logic |
| Form Requests | Validation rules | Business logic |
| Controllers | Read input into variables, call one service method, return a Resource | Queries, business rules |
| Services (`app/Services`) | All business logic: rules, transactions, locks, audit | HTTP details |
| Models | Relations, `$fillable`, `$hidden`, casts, small helpers | Business logic |
| Enums | `MinerStatus`, `AuditAction` | |
| Resources | The JSON shape of a response | Logic |
| Jobs | Load the miner and call the service | Business logic |
| Exceptions | Named business errors, mapped to HTTP codes in `bootstrap/app.php` | |
| Migrations | Schema only | Data |
| Seeders, factories | Demo and test data | Schema |

General rules:

- One class, one job. Small methods with clear names.
- Every intermediate result goes into a named variable; no nested calls in a return statement.
- Services are injected with full names (`$customerService`, `$minerService`).
- Type hints and return types everywhere; enums instead of strings; named HTTP status constants.
- Configuration comes from `config/*.php`; `env()` is only used there.
- Comments explain why, and every class, method and property has a docblock.
- Lists are always paginated, 20 per page. Tables that grow without limit use cursor pagination.
- Audit rows are only written by `AuditLogService::record()`.
- Pint before every commit.

Request and response handling:

```
HTTP request -> FormRequest (validated()) -> Controller -> Service -> Resource -> HTTP response
```

- Controllers only use `$request->validated()`, so extra fields (for example `pool_url` sent by an admin) are dropped.
- Services take plain values, never the request, so jobs and commands can reuse them.
- Every response goes through a Resource. Status codes: `201` create, `202` pool-change request, `204` delete and logout.
- Error codes and bodies are listed in the [API reference](API.md#responses-and-errors).

## 3. Folder structure

```
app/
├── Console/Commands/DispatchMinerPolls.php     miners:poll
├── Enums/                                      MinerStatus, AuditAction
├── Exceptions/                                 InvalidConfirmationCodeException, CustomerHasMinersException
├── Http/
│   ├── Controllers/Admin/                      AdminAuthController, CustomerController, MinerController,
│   │                                           MinerAssignmentController, AuditLogController
│   ├── Controllers/Customer/                   AuthController, MinerController, PoolChangeController
│   ├── Requests/                               LoginRequest, Admin/*, Customer/*
│   └── Resources/                              AdminResource, CustomerResource, MinerResource,
│                                               PendingPoolChangeResource, AuditLogResource
├── Jobs/PollMinerStatus.php
├── Mail/PoolChangeCodeMail.php
├── Models/                                     Admin, Customer, Miner, PendingPoolChange, MinerAuditLog
├── Providers/AppServiceProvider.php            morph map, rate limiters, trusted proxies, route ID patterns
└── Services/                                   AuthService, CustomerService, MinerService,
                                                PoolChangeService, AuditLogService, MinerStatusService
config/miners.php                               polling timeouts, fake device address
database/factories, migrations, seeders
fake-device/server.php
routes/api.php, routes/console.php
tests/Feature/{Admin,Auth,Customer,Jobs}
docs/
```

## 4. Database

| Table | Purpose |
|---|---|
| `admins` | Facility staff accounts |
| `customers` | Customer accounts (the brief's "User") |
| `miners` | Machines: `customer_id` (nullable), `ip`, `port`, `pool_url`, `worker_name`, `status`; unique `ip` + `port` |
| `pending_pool_changes` | Requested changes waiting for their code: hashed code, `attempts`, `expires_at`, `confirmed_at`, `cancelled_at` |
| `miner_audit_logs` | Who, which miner, old value, new value, IP, time. No foreign keys |

Every field, index and seeder: [Database](implementation/01-database.md).

## 5. Authentication

- Two account tables and two logins: `/api/admin/login`, `/api/customer/login`.
- Login returns an access token (15 minutes, ability `admin` or `customer`) and a refresh token (7 days, ability `admin-refresh` or `customer-refresh`).
- Route groups need the matching ability; the wrong token type gets `403`.
- Refresh rotates both tokens; logout ends one login; a new password ends every login of that customer.
- Rate limits on login, refresh and the pool change.

Details: [Routes, auth and security](implementation/02-routes-auth-security.md).

## 6. Endpoints

| Group | Endpoints |
|---|---|
| Admin auth | `POST /admin/login`, `/admin/refresh`, `/admin/logout` |
| Customers | `GET`, `POST /admin/customers`; `GET`, `PUT`, `DELETE /admin/customers/{id}` |
| Miners | `GET`, `POST /admin/miners`; `GET`, `PUT`, `DELETE /admin/miners/{id}` |
| Assignment | `PATCH /admin/miners/{id}/assign`, `/admin/miners/{id}/unassign` |
| Audit | `GET /admin/audit-logs` |
| Customer auth | `POST /customer/login`, `/customer/refresh`, `/customer/logout` |
| Own miners | `GET /customer/miners`, `/customer/miners/{id}` |
| Pool change | `POST /customer/miners/{id}/pool-change`, `/customer/pool-changes/{id}/confirm` |

Requests, responses and errors: [API reference](API.md).

## 7. Polling architecture

```
cron every minute (Docker: scheduler service)
  every 5 minutes, withoutOverlapping, onOneServer
miners:poll
  reads miner ids in chunks of 100, no HTTP calls
  dispatches one PollMinerStatus per miner (unique per miner)
queue "polling", own worker
PollMinerStatus -> MinerStatusService::poll()
  GET http://{ip}:{port}/status   3s connect, 5s total, no redirects
  online / offline from a valid answer is saved
  anything else: status = unreachable + line in storage/logs/miners-YYYY-MM-DD.log
```

| Requirement | How it is met |
|---|---|
| Every 5 minutes | Scheduler, `everyFiveMinutes()` |
| No pile-up while a device is down | `ShouldBeUnique` per miner, 5-second timeout, `tries = 1`, `withoutOverlapping()` and `onOneServer()` |
| Never save broken data | Only `online` / `offline` from a valid answer; otherwise our own `unreachable` |
| Many miners | Ids read in chunks of 100; one job per miner; more `polling` workers poll faster |

One job per miner, not one job for all: a dead device only delays its own job, workers poll in parallel, the unique lock works per miner, and one failure can't stop the round.

Details: [Jobs, queues, scheduler, mail](implementation/06-jobs-queue-scheduler.md).

## 8. Phases

| # | Phase | Result |
|---|---|---|
| 1 | Setup | Docker stack, Laravel 12, Sanctum, `.env`, `config/miners.php`, logging channel, abilities middleware, `phpunit.xml` on SQLite |
| 2 | Database | Migrations, models, enums |
| 3 | Seeders and factories | 1 admin, 2 customers, 5 miners on the fake device |
| 4 | Auth | Admin and customer login, refresh, logout, rate limits |
| 5 | Customer management | `CustomerService`, requests, resource |
| 6 | Miner management and assignment | `MinerService`, assign and unassign with audit |
| 7 | Pool change | `PoolChangeService`, code email, confirm with audit |
| 8 | Fake device | `fake-device/server.php` on ports 9000 to 9009 |
| 9 | Polling | `PollMinerStatus`, `MinerStatusService`, `miners:poll`, schedule |
| 10 | Postman and docs | One Postman collection, README and the docs in `docs/` |

Every phase ends with the tests passing and Pint clean.

## 9. Testing

Feature tests with PHPUnit, `RefreshDatabase`, SQLite in memory. Data from factories; `Mail::fake()`, `Http::fake()`, `Queue::fake()` and `travel()` for time.

| Test file | Scenarios |
|---|---|
| `Admin/AdminAuthTest` | A1 to A10: logins, wrong token type, expiry, logout, login limits |
| `Auth/TokenRefreshTest` | R1 to R9: refresh, rotation, token types, expiry, per-account limit |
| `Admin/CustomerManagementTest` | C1 to C10: create, search, update, delete rules, password change |
| `Admin/MinerManagementTest` | M1 to M9: register, pool fields ignored, filters, unique address, cursor pagination |
| `Admin/MinerAssignmentTest` | S1 to S5: assign, unassign, audit, old owner's code cancelled |
| `Customer/PoolChangeOwnershipTest` (required) | O1 to O5: another customer always gets `404` and nothing changes |
| `Customer/PoolChangeConfirmationTest` | P1 to P12: the two steps, code rules, limits, queued email |
| `Jobs/PollMinerStatusTest` (required) | J1 to J14: valid answers, every failure type, no pile-up, IPv6, redirects |

Every scenario and the latest results: [Tests](implementation/08-tests.md).

## 10. Postman

One collection, `docs/postman/miner-control.postman_collection.json`, with six variables: `base_url`, `admin_token`, `admin_refresh_token`, `customer_token`, `customer_refresh_token`, `pending_change_id`. Login and refresh save the tokens; Request pool change saves `pending_change_id`, which Confirm pool change uses in its URL. URLs use the seeded IDs (customer 1, miners 1 to 5); Update miner and Delete miner use miner 6, the one created by Register miner.

Demo order: admin login, create customer, register miner, assign, customer login, list miners, request pool change, read the code in Mailpit, confirm, admin audit log.

## 11. Definition of done

- [x] Every PRD requirement met
- [x] `php artisan test` passes (82 tests)
- [x] Pint clean
- [x] No business logic in controllers, jobs or models
- [x] README and `docs/` up to date
- [x] End-to-end run on MySQL against a freshly seeded database (19 of 19 steps passed)
