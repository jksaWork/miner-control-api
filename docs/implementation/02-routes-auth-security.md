# 2. Routes, authentication and security

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

Files: `routes/api.php`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php`, `config/auth.php`, `config/sanctum.php`.

## 2.1 Request flow (every endpoint)

```
HTTP request
  -> route middleware: auth:sanctum -> abilities:<admin|customer|...-refresh> -> throttle:<limiter>
  -> FormRequest            validate input (422 on failure); controller only uses validated()
  -> Controller             read input into variables, call ONE service method, build the Resource
  -> Service                all business logic, transactions, audit
  -> API Resource           JSON shape ({ "data": ... })
HTTP response
Errors: bootstrap/app.php maps them to JSON (401/403/404/409/422/429)
```

## 2.2 All routes

**Admin: `/api/admin`**

| Method | Path | Middleware | Controller@method |
|---|---|---|---|
| POST | `/login` | `throttle:login` | `AdminAuthController@login` |
| POST | `/refresh` | `auth:sanctum`, `abilities:admin-refresh`, `throttle:refresh` | `AdminAuthController@refresh` |
| POST | `/logout` | `auth:sanctum`, `abilities:admin` | `AdminAuthController@logout` |
| GET | `/customers` | admin | `CustomerController@index` |
| POST | `/customers` | admin | `CustomerController@store` |
| GET | `/customers/{customer}` | admin | `CustomerController@show` |
| PUT/PATCH | `/customers/{customer}` | admin | `CustomerController@update` |
| DELETE | `/customers/{customer}` | admin | `CustomerController@destroy` |
| GET | `/miners` | admin | `Admin\MinerController@index` |
| POST | `/miners` | admin | `Admin\MinerController@store` |
| GET | `/miners/{miner}` | admin | `Admin\MinerController@show` |
| PUT/PATCH | `/miners/{miner}` | admin | `Admin\MinerController@update` |
| DELETE | `/miners/{miner}` | admin | `Admin\MinerController@destroy` |
| PATCH | `/miners/{miner}/assign` | admin | `MinerAssignmentController@assign` |
| PATCH | `/miners/{miner}/unassign` | admin | `MinerAssignmentController@unassign` |
| GET | `/audit-logs` | admin | `AuditLogController@index` |

"admin" = `auth:sanctum` + `abilities:admin`.

**Customer: `/api/customer`**

| Method | Path | Middleware | Controller@method |
|---|---|---|---|
| POST | `/login` | `throttle:login` | `Customer\AuthController@login` |
| POST | `/refresh` | `auth:sanctum`, `abilities:customer-refresh`, `throttle:refresh` | `Customer\AuthController@refresh` |
| POST | `/logout` | customer | `Customer\AuthController@logout` |
| GET | `/miners` | customer | `Customer\MinerController@index` |
| GET | `/miners/{miner}` | customer | `Customer\MinerController@show` |
| POST | `/miners/{miner}/pool-change` | customer, `throttle:pool-change`, `throttle:pool-change-request` | `PoolChangeController@request` |
| POST | `/pool-changes/{pendingChange}/confirm` | customer, `throttle:pool-change` | `PoolChangeController@confirm` |

"customer" = `auth:sanctum` + `abilities:customer`. Route ids `{customer}`, `{miner}`, `{pendingChange}` must be numeric (`Route::pattern` in `AppServiceProvider`), otherwise 404.

## 2.3 Authentication (Sanctum tokens)

- **Two account tables, two logins:** `/api/admin/login` checks only `admins`, `/api/customer/login` checks only `customers`. Unknown email and wrong password give the same `401 Invalid credentials.`
- **Each login = one session with two tokens** (names `access:{session}` / `refresh:{session}`):

| Token | Lifetime (env) | Ability | Opens |
|---|---|---|---|
| Access | 15 min (`ACCESS_TOKEN_MINUTES`) | `admin` / `customer` | The API |
| Refresh | 7 days (`REFRESH_TOKEN_DAYS`) | `admin-refresh` / `customer-refresh` | Only its own `/refresh` |

- **Refresh rotates:** the used refresh token and the session's access token are deleted, a new pair is issued. Deleting the used token first (and checking the delete count) means two parallel refreshes can't both succeed.
- **Logout** deletes that session's two tokens; other devices stay logged in.
- **Password change by admin** deletes all of the customer's tokens.
- **Why 403 vs 401:** no/expired/deleted token gives 401; valid token with the wrong ability (customer on admin route, refresh token on the API, customer refresh token on admin refresh) gives 403.
- `config/sanctum.php`: `expiration => null` (every token has its own `expires_at`), `guard => []` (no cookie login, bearer tokens only).
- `AppServiceProvider` registers `Relation::enforceMorphMap(['admin' => Admin::class, 'customer' => Customer::class])`, so token and audit rows store `admin`/`customer`, not class names.

## 2.4 Rate limits (`AppServiceProvider::configureRateLimiting`)

| Limiter | Route(s) | Limits | Protects against |
|---|---|---|---|
| `login` | both `/login` | 8/min per email+IP **and** 30/min per IP | Password guessing; credential stuffing across emails |
| `refresh` | both `/refresh` | 15/min per token owner, 450/min per IP | Refresh abuse without punishing users behind one IP |
| `pool-change` | request + confirm | 8/min per customer, 90/min per IP | Code spam and fast guessing |
| `pool-change-request` | request only | 8/hour **and** 15/day per customer | How many codes a stolen token can get |

The numbers are in `config/rate_limits.php`. With the 5-wrong-codes limit per code, a stolen token gets at most 75 guesses a day (15 codes x 5) against 1,000,000 codes. Limits answer **429**.

`TRUSTED_PROXIES` (`config/app.php`, applied in `AppServiceProvider::configureTrustedProxies`) lists the load balancers whose `X-Forwarded-For` header is trusted, so `ip()` returns the client's IP.

## 2.5 Error mapping (`bootstrap/app.php`)

| Situation | Status | Body |
|---|---|---|
| Validation failed | 422 | `{message, errors: {field: [...]}}` (Laravel default) |
| `InvalidConfirmationCodeException` (wrong/expired/used/cancelled code) | 422 | `{message: "The confirmation code is invalid or has expired."}` |
| `CustomerHasMinersException` | 409 | `{message: "This customer still has miners. Unassign them first."}` |
| Not found **or not yours** (any `/api/*`) | 404 | `{message: "Not found."}`: same body, no model names |
| No / expired token | 401 | `{message: "Unauthenticated."}` |
| Wrong ability | 403 | `{message: "Invalid ability provided."}` |
| Rate limit | 429 | `{message: "Too Many Attempts."}` plus `Retry-After` |

- `shouldRenderJsonWhen`: every `/api/*` error is JSON, even without an `Accept` header.
- Expected HTTP errors on `/api/*` (403, 405, 429, ...) return only `{message}` with their status and headers, also when `APP_DEBUG` is on. Unexpected errors (500) keep Laravel's normal debug output locally.
- `dontReport`: the two business exceptions are expected outcomes, so they are not written to the error log.

## 2.6 Security rules (where each is enforced)

| Rule | Enforced in |
|---|---|
| A customer only sees/changes own miners (404 otherwise) | Every customer miner query goes through `$customer->miners()` (`MinerService`, `PoolChangeService`); a pending change is looked up with `where('customer_id', $customer->id)` |
| Admins never write `pool_url` / `worker_name` | Not in any admin FormRequest; `Miner::$fillable` is only `ip`, `port` |
| Pool change needs a second step | `PoolChangeService`: emailed 6-digit code, hashed, 10 min, single use, 5 wrong tries, newest code only |
| Every change is audited with who/miner/old/new/IP/time | `AuditLogService::record` inside the same transaction |
| Reassign/unassign kills the old owner's code | `MinerService::changeOwner` cancels open pending changes |
| No pile-up / no broken data from devices | `PollMinerStatus` + `MinerStatusService` (see `06-jobs-queue-scheduler.md`) |
