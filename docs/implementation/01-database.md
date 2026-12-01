# 1. Database

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

MySQL 8.4 in Docker; the tests use SQLite in memory. Tables are created by the migrations in `database/migrations/`, and demo data comes from the seeders (§1.9).

## 1.1 Overview

```
admins                    customers ──1──────N── miners ──1──────N── pending_pool_changes
(no link to customers)        │                    │                        │
                              └────────1────────N──┼────────────────────────┘ (customer_id)
                                                   │
miner_audit_logs  (miner_id, actor_type + actor_id: NO foreign keys on purpose)
personal_access_tokens (tokenable_type + tokenable_id: admin or customer)
```

| Table | Owner of the data | Written by | Read by |
|---|---|---|---|
| `admins` | Facility staff accounts | `AdminSeeder` | `AuthService::loginAdmin` |
| `customers` | Customer accounts | `CustomerService` | `AuthService::loginCustomer`, `CustomerService`, `MinerService::assign` |
| `miners` | Physical machines | `MinerService`, `PoolChangeService::confirmChange`, `MinerStatusService` | All miner endpoints, `miners:poll` |
| `pending_pool_changes` | Step 1 of a pool change | `PoolChangeService`, `MinerService::changeOwner` | `PoolChangeService::confirmChange` |
| `miner_audit_logs` | History of changes | `AuditLogService::record` only | `AuditLogService::paginate` |
| `personal_access_tokens` | Login sessions | Sanctum via `AuthService` | Sanctum guard on every request |
| `jobs`, `failed_jobs`, `job_batches` | Queue | Laravel queue | Queue workers |
| `cache`, `cache_locks` | Cache + locks | Laravel cache | Rate limiters, `ShouldBeUnique`, scheduler locks |
| `sessions` | Web sessions | Laravel | Web routes only (the API is token-based) |

---

## 1.2 `admins`
Migration: `2026_12_01_000001_create_admins_table.php`, Model: `App\Models\Admin`

| Field | Type | Why it exists | Where it is used |
|---|---|---|---|
| `id` | bigint PK | Identity | Token owner (`tokenable_id`), audit actor (`actor_id`) |
| `name` | string | Display name | `AdminResource` |
| `email` | string, **unique** | Login name; unique so one email = one admin | `AuthService::loginAdmin` (`where('email')`) |
| `password` | string | bcrypt hash (model cast `hashed`) | `AuthService::checkPassword` |
| `created_at`, `updated_at` | timestamps | Laravel default | - |

**Why a separate table:** admins and customers have different powers. A separate table means an admin can never accidentally be a customer (or the reverse), and each login only looks in its own table.

## 1.3 `customers`
Migration: `2026_12_01_000002_create_customers_table.php`, Model: `App\Models\Customer` (the brief's "User")

| Field | Type | Why it exists | Where it is used |
|---|---|---|---|
| `id` | bigint PK | Identity | `miners.customer_id`, `pending_pool_changes.customer_id`, token owner, audit actor |
| `name` | string, **indexed** | Display name; index for the admin prefix search | `CustomerService::paginate` (`name LIKE 'ali%'`) |
| `email` | string, **unique** | Login name; where the confirmation code is sent | `AuthService::loginCustomer`, `PoolChangeCodeMail` recipient, search |
| `password` | string | bcrypt hash (cast `hashed`) | Login; a new password deletes all the customer's tokens |
| `created_at`, `updated_at` | timestamps | Shown in `CustomerResource` | - |

## 1.4 `miners`
Migration: `2026_12_01_000003_create_miners_table.php`, Model: `App\Models\Miner`

| Field | Type | Why it exists | Where it is used |
|---|---|---|---|
| `id` | bigint PK | Identity | All miner routes, job unique key |
| `customer_id` | FK to `customers.id`, **nullable**, indexed, `restrictOnDelete` | The owner. `null` = installed but not assigned. Restrict: the DB refuses to delete a customer who still owns miners | Ownership check `$customer->miners()`, assign/unassign, admin filter `?customer_id=` |
| `ip` | string(45) | Device address (45 = longest IPv6 text) | Poll URL `http://{ip}:{port}/status` (IPv6 in brackets) |
| `port` | unsigned smallint | Device API port | Poll URL |
| `pool_url` | string, nullable | Where the miner sends its work = **who gets paid**. Empty until the owner sets it | At runtime changed only by `PoolChangeService::confirmChange` (the demo seeder also sets it) |
| `worker_name` | string(64), nullable | Account/worker at the pool | Same as `pool_url` |
| `status` | string(20), default `offline`, **indexed** | Last known state: `online` / `offline` / `unreachable` (`MinerStatus` enum) | At runtime written only by `MinerStatusService` (the seeder sets `offline`); admin filter `?status=` |
| `created_at`, `updated_at` | timestamps | | `MinerResource` |
| **unique (`ip`, `port`)** | index | One row per physical device: the same machine can't be registered twice and given to two customers | `StoreMinerRequest`/`UpdateMinerRequest` rule + race-safe 422 in `MinerService` |

**Fillable:** only `ip`, `port`. `customer_id`, `pool_url`, `worker_name`, `status` are set explicitly by services, never from request data.

## 1.5 `pending_pool_changes`
Migration: `2026_12_01_000004_create_pending_pool_changes_table.php`, Model: `App\Models\PendingPoolChange`

Step 1 of the two-step pool change. The miner is **not** changed until a row here is confirmed.

| Field | Type | Why it exists | Where it is used |
|---|---|---|---|
| `id` | bigint PK | Id the customer confirms (`/pool-changes/{id}/confirm`) | `PendingPoolChangeResource`, confirm route |
| `customer_id` | FK to `customers.id`, cascade | Who requested it; confirm looks it up **per customer** (someone else's = 404) | `PoolChangeService::confirmChange` |
| `miner_id` | FK to `miners.id`, cascade | Which miner. Cascade: deleting a miner deletes its pending changes | Ownership re-check in confirm |
| `new_pool_url` | string | The requested pool URL (also shown in the email so the owner can spot a fake request) | Applied on confirm; audit `new_values` |
| `new_worker_name` | string(64) | The requested worker name (also shown in the email) | Applied on confirm; audit `new_values` |
| `code_hash` | string | bcrypt hash of the 6-digit code. **Never the plain code** | `Hash::check` on confirm |
| `attempts` | unsigned tinyint, default 0 | Wrong codes tried. At 5 the change is cancelled (anti brute force) | `PoolChangeService::registerWrongAttempt` |
| `expires_at` | timestamp | Code lifetime = 10 minutes | `isUsable()` |
| `confirmed_at` | timestamp, nullable | Set when used, so a code works once | `isUsable()`, scope `open()` |
| `cancelled_at` | timestamp, nullable | Set by: a newer request for the same miner, a reassign/unassign, or 5 wrong codes | `isUsable()`, scope `open()` |
| `created_at`, `updated_at` | timestamps | | - |

`isUsable()` = not confirmed **and** not cancelled **and** `expires_at` in the future.

## 1.6 `miner_audit_logs`
Migration: `2026_12_01_000005_create_miner_audit_logs_table.php`, Model: `App\Models\MinerAuditLog`

The audit trail the task asks for: **who, which miner, old value, new value, IP, time.**

| Field | Type | Why it exists | Task requirement |
|---|---|---|---|
| `id` | bigint PK | Order + cursor pagination (newest first) | - |
| `action` | string(32), indexed | `pool_changed` / `miner_assigned` / `miner_unassigned` (`AuditAction` enum); admin filter `?action=` | - |
| `actor_type` + `actor_id` | `morphs('actor')`, composite index | Who did it. `admin` (assign/unassign) or `customer` (pool change): two tables, so polymorphic | **who** |
| `miner_id` | unsigned bigint, indexed | Which miner; admin filter `?miner_id=` | **which miner** |
| `old_values` | json, nullable | Values before (`{pool_url, worker_name}` or `{customer_id}`) | **old value** |
| `new_values` | json | Values after | **new value** |
| `ip` | string(45), nullable | Client IP of the request (`$request->ip()`, real IP behind a load balancer via `TRUSTED_PROXIES`) | **IP** |
| `created_at` | timestamp, default now | When. No `updated_at`: rows are never updated | **time** |

**No foreign keys on purpose:** audit rows must survive when a miner, customer or admin is deleted. Written only by `AuditLogService::record()`, inside the same DB transaction as the change itself.

| `action` | `actor_type` | `old_values` to `new_values` |
|---|---|---|
| `pool_changed` | `customer` | `{pool_url, worker_name}` to `{pool_url, worker_name}` |
| `miner_assigned` | `admin` | `{customer_id: old or null}` to `{customer_id: new}` |
| `miner_unassigned` | `admin` | `{customer_id: old}` to `{customer_id: null}` |

## 1.7 `personal_access_tokens` (Sanctum)
Migration: `2026_11_30_200341_create_personal_access_tokens_table.php`

| Field | Why | How this app uses it |
|---|---|---|
| `tokenable_type` + `tokenable_id` | Token owner (polymorphic) | `admin` or `customer` (short names from the morph map in `AppServiceProvider`) |
| `name` | Label | `access:{session}` / `refresh:{session}`: the session id links the two tokens of one login |
| `token` | SHA-256 of the token, unique | Lookup on every request (the plain token is shown once at login) |
| `abilities` | JSON list | `["admin"]`, `["customer"]`, `["admin-refresh"]`, `["customer-refresh"]`: decides which routes a token opens |
| `last_used_at` | Sanctum updates it on each request | - |
| `expires_at` | Per-token expiry, indexed | Access 15 min, refresh 7 days (`sanctum.expiration` is `null`) |

Rows are deleted on logout, refresh (rotation), customer delete, password change, and daily by `sanctum:prune-expired --hours=24`.

## 1.8 Framework tables

| Table | Used for in this app |
|---|---|
| `jobs` | Queued `PollMinerStatus` (queue `polling`) and `PoolChangeCodeMail` (queue `mail`, encrypted payload) |
| `failed_jobs` | Jobs that failed after their tries |
| `job_batches` | Laravel default, not used |
| `cache` | Rate limiter counters (`CACHE_STORE=database`) |
| `cache_locks` | `ShouldBeUnique` lock per miner (no pile-up), scheduler `withoutOverlapping` / `onOneServer` |
| `sessions` | Laravel web sessions only |

## 1.9 Seeders (data only)

| Seeder | Creates | Idempotent by |
|---|---|---|
| `AdminSeeder` | `admin@example.com` / `password` | `updateOrCreate` on email |
| `CustomerSeeder` | `alice@example.com`, `bob@example.com` / `password` | `updateOrCreate` on email |
| `MinerSeeder` | 5 miners on the fake device `172.28.0.50`, ports 9000–9004: 2 for alice, 2 for bob, 1 unassigned. Miner 1 (9000) starts `online` and miner 2 (9001) `offline`, matching the fake device's fixed answers on those ports; the rest start `offline` until the first poll | `firstOrNew` on (`ip`, `port`) |

## 1.10 Indexes and why

| Index | Serves |
|---|---|
| `admins.email`, `customers.email` unique | Login lookup; no duplicate accounts |
| `customers.name` | Admin prefix search `name LIKE 'ali%'` |
| `miners.customer_id` (FK) | `$customer->miners()` on every customer request; admin filter |
| `miners.status` | Admin filter `?status=` |
| `miners (ip, port)` unique | One record per device |
| `pending_pool_changes.miner_id` / `customer_id` (FK) | Cancel open changes per miner; confirm lookup per customer |
| `miner_audit_logs.action`, `miner_id`, `(actor_type, actor_id)` | Admin filters; newest-first cursor uses the primary key |
| `personal_access_tokens.token` unique, `expires_at` | Token lookup; pruning |
