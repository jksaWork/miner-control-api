# 7. Models, enums, exceptions and configuration

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

## 7.1 Models: `app/Models/`

Models hold relations, `$fillable`, `$hidden`, casts and tiny helpers: **no business logic**.

| Model | Table | Relations | `$fillable` | Casts / helpers | Notes |
|---|---|---|---|---|---|
| `Admin` | `admins` | - | name, email, password | `password` hashed | `HasApiTokens`; `password` hidden |
| `Customer` | `customers` | `miners()` hasMany | name, email, password | `password` hashed | `HasApiTokens`; `password` hidden; the brief's "User" |
| `Miner` | `miners` | `customer()` belongsTo, `pendingPoolChanges()` hasMany | **ip, port only** | `port` int, `status` cast to `MinerStatus` | Default `status = offline`. Owner, pool, worker, status are set by services only |
| `PendingPoolChange` | `pending_pool_changes` | `miner()`, `customer()` belongsTo | customer_id, new_pool_url, new_worker_name, code_hash, expires_at | dates, `attempts` int; scope `open()`; `isUsable()` | `code_hash` hidden |
| `MinerAuditLog` | `miner_audit_logs` | `actor()` morphTo (admin or customer) | action, miner_id, old_values, new_values, ip | `action` cast to `AuditAction`, old/new cast to array, `created_at` datetime | `UPDATED_AT = null` (write-once) |

## 7.2 Enums: `app/Enums/`

| Enum | Values | Used for |
|---|---|---|
| `MinerStatus` | `online`, `offline`, `unreachable` | `miners.status`. `reportable()` = `[online, offline]`: the only values a device may set. `unreachable` is our own |
| `AuditAction` | `pool_changed`, `miner_assigned`, `miner_unassigned` | `miner_audit_logs.action`, filter validation |

## 7.3 Exceptions: `app/Exceptions/`

| Exception | Thrown by | HTTP |
|---|---|---|
| `InvalidConfirmationCodeException` | `PoolChangeService::confirmChange`: wrong, expired, used, cancelled, or locked after 5 tries (one message for all) | 422 |
| `CustomerHasMinersException` | `CustomerService::delete` | 409 |

Mapped in one place, `bootstrap/app.php`; both are in `dontReport` (expected, not bugs).

## 7.4 Configuration

`env()` is only called inside `config/*.php`; the application code reads `config(...)`.

| Config | Key | Env | Default | Used by |
|---|---|---|---|---|
| `config/miners.php` | `polling.connect_timeout` | `MINER_POLL_CONNECT_TIMEOUT` | 3 | `MinerStatusService`: seconds to open the device connection |
| | `polling.timeout` | `MINER_POLL_TIMEOUT` | 5 | `MinerStatusService`: seconds for the whole request (connect included) |
| | `fake_device.ip` / `port` | `FAKE_DEVICE_IP` / `FAKE_DEVICE_PORT` | 127.0.0.1 / 9000 | `MinerSeeder` (Docker: 172.28.0.50, first port 9000) |
| `config/sanctum.php` | `expiration` | - | `null` | Every token has its own expiry instead |
| | `guard` | - | `[]` | No cookie auth; bearer tokens only |
| | `access_token_minutes` | `ACCESS_TOKEN_MINUTES` | 15 | `AuthService` |
| | `refresh_token_days` | `REFRESH_TOKEN_DAYS` | 7 | `AuthService` |
| `config/app.php` | `timezone` | `APP_TIMEZONE` | `UTC` (`.env.example`: `Asia/Dubai`) | Every date is saved and shown in this timezone |
| | `trusted_proxies` | `TRUSTED_PROXIES` | `null` (`.env.example`: empty) | `AppServiceProvider`: real client IP behind a load balancer |
| `config/auth.php` | providers `admins`, `customers` | - | - | Two separate account tables |
| `config/rate_limits.php` | `login`, `refresh`, `pool_change`, `pool_change_request` | - | see the file | Every rate limit number (`AppServiceProvider::configureRateLimiting`) |
| `config/logging.php` | channel `miners` | - | daily, 14 days | Every poll: successes and failures |

Other `.env` values (Docker): `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database` (needed for `ShouldBeUnique` locks), `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025`.

## 7.5 `AppServiceProvider::boot()`

1. `Relation::enforceMorphMap(['admin' => Admin, 'customer' => Customer])`: short type names in tokens and audit rows.
2. `configureRateLimiting()`: `login`, `refresh`, `pool-change`, `pool-change-request` (see `02-routes-auth-security.md`).
3. `configureTrustedProxies()`: `TrustProxies::at(...)` from `TRUSTED_PROXIES`.
4. `configureDateOutput()`: dates in JSON keep the app timezone with the offset (`2026-12-01T12:37:43+04:00`); without it Laravel would convert them to UTC.
5. `Route::pattern`: `{customer}`, `{miner}`, `{pendingChange}` must be numeric.
