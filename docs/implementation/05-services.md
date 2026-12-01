# 5. Services (all business logic)

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

Folder: `app/Services/`. Services receive plain values (never the HTTP request), so jobs and commands can reuse them. They own transactions, locking and audit writing.

| Service | Responsibility |
|---|---|
| `AuthService` | Login, token refresh, logout (admins and customers) |
| `CustomerService` | Admin customer management |
| `MinerService` | Admin miner management + assignment; customer read access |
| `PoolChangeService` | The two-step pool change (request, code, confirm) |
| `AuditLogService` | The only writer of audit rows; audit list |
| `MinerStatusService` | Polls one device and saves only valid data |

**Lock order rule (everywhere):** inside a transaction, lock the **miner row first**, then its pending changes. `MinerService::changeOwner`, `PoolChangeService::requestChange` and `confirmChange` all follow it, so they can't deadlock each other.

---

## 5.1 `AuthService`

| Method | Steps | Errors |
|---|---|---|
| `loginAdmin(email, password)` | 1. Find the admin by email in `admins`. 2. `checkPassword()`. 3. New session id (UUID). 4. `issueTokenPair()`. 5. Return `['account', 'tokens']` | `AuthenticationException` gives 401 |
| `loginCustomer(email, password)` | Same, in `customers` | 401 |
| `refresh(account)` | 1. Current token = the refresh token; read its session id from its name. 2. Transaction: delete that refresh token **by id and check the delete count**; 0 means another request already used it gives 401. 3. Delete the session's old access token. 4. Issue a new pair for the same session | 401 |
| `logout(account)` | Delete the current token and both tokens of its session (`access:{session}`, `refresh:{session}`). Other sessions untouched. Does nothing for a non-stored token (tests) | - |
| `issueTokenPair(account, session)` *(private)* | Ability from the account type (`getMorphClass()` to `admin`/`customer`). Access token: ability `[type]`, expires now + 15 min. Refresh token: ability `[type-refresh]`, now + 7 days. Returns `token_type`, both tokens, both expiry times | - |
| `checkPassword(account, password)` *(private)* | Fails when the account is null or `Hash::check` fails: one message for both | 401 |
| `newSessionId`, `accessTokenName`, `refreshTokenName`, `sessionOf` *(private)* | UUID; `access:{s}` / `refresh:{s}`; read `{s}` back from a token name | - |

## 5.2 `CustomerService`

| Method | Steps |
|---|---|
| `paginate(?search)` | Customers with `miners_count`; if a search is given, `whereNameOrEmailStartsWith()`; order by id; 20 per page |
| `find(id)` | One customer with `miners_count`, or 404 |
| `create(data)` | `Customer::create` (password hashed by the model cast); load `miners_count` |
| `update(id, data)` | An empty password is removed from the data (the current one is kept). Transaction: save; **if the password changed, delete all the customer's tokens** (logged out everywhere) |
| `delete(id)` | If the customer owns miners, throw `CustomerHasMinersException` (409). Otherwise, in a transaction: delete their tokens (polymorphic, no FK cascade), then the customer. The DB `restrictOnDelete` FK also blocks it |
| `whereNameOrEmailStartsWith(query, search)` *(private)* | Escape `%`, `_`, `\` in the text, then `name LIKE 'text%' OR email LIKE 'text%'`. Prefix match can use the indexes; a leading `%` would scan the table |

## 5.3 `MinerService`

**Admin**

| Method | Steps |
|---|---|
| `paginateAll(filters)` | Miners with `customer` eager-loaded (no N+1); optional `customer_id`, `status`, `unassigned` filters; order by id; **cursor** pagination, 20 |
| `find(id)` | Miner with owner, or 404 |
| `register(data, admin, ip)` | Transaction: create with `ip`, `port` only. If `customer_id` is given, call `assign()` (audited). A unique (ip, port) DB error becomes a 422 (`duplicateAddressError`) |
| `update(id, data)` | Set `ip`, `port`, save; duplicate address gives 422 |
| `delete(id)` | Delete. Pending changes go by FK cascade; audit rows stay (no FK) |
| `assign(minerId, customerId, admin, ip)` | Load the customer (404 if missing) returns `changeOwner(..., MinerAssigned)` |
| `unassign(minerId, admin, ip)` | `changeOwner(..., null, MinerUnassigned)` |

**Customer**

| Method | Steps |
|---|---|
| `paginateForCustomer(customer)` | `$customer->miners()`; order by id; 20 per page |
| `findForCustomer(customer, id)` | `$customer->miners()->findOrFail($id)`: another customer's miner is **404**, not 403, so ids can't be probed |

**Private**

| Method | Steps |
|---|---|
| `changeOwner(minerId, newOwner, action, admin, ip)` | Transaction: 1. Lock the miner row. 2. Remember `{customer_id: old}` / `{customer_id: new}`. 3. **Cancel all open pending changes** of this miner (old owner's code dies). 4. Set `customer_id`, save. 5. `auditLogService->record(...)`. 6. Return the miner with its owner |
| `duplicateAddressError()` | `ValidationException` with "A miner with this IP and port is already registered." |

## 5.4 `PoolChangeService` (the core)

Constants: `CODE_TTL_MINUTES = 10`, `MAX_ATTEMPTS = 5`.

### `requestChange(customer, minerId, data)` to `PendingPoolChange`
1. `generateCode()`: random 6 digits from `random_int` (secure), zero-padded.
2. Hash it (`Hash::make`); only the hash is stored. `expires_at` = now + 10 min.
3. Transaction:
   1. **Lock the owner's miner** via `$customer->miners()->lockForUpdate()->findOrFail()`: ownership check (404) under the lock; also serialises two parallel requests.
   2. Cancel older open requests for this miner (only the newest code works).
   3. Create the pending change.
4. After commit: send `PoolChangeCodeMail` (queued on `mail`, encrypted).
5. Return the pending change. **The miner itself is unchanged.**

### `confirmChange(customer, pendingId, code, ip)` to `Miner`
1. Find the pending change **for this customer** (someone else's gives 404).
2. Not usable (expired / confirmed / cancelled) gives 422, without counting an attempt.
3. Wrong code: `registerWrongAttempt()`, then 422. (Checked before the transaction: bcrypt is slow and must not hold locks.)
4. Transaction:
   1. Lock the miner through `$customer->miners()`: **ownership re-check** (it may have been reassigned after the code was sent).
   2. Lock the pending change and check it is still usable (two parallel confirms can't both win).
   3. Save `pool_url`, `worker_name` on the miner.
   4. Set `confirmed_at`.
   5. `auditLogService->record(PoolChanged, customer, miner, old, new, ip)`.
5. Return the updated miner.

### `registerWrongAttempt(pending)` *(private)*
Two atomic UPDATEs: `attempts + 1`; then set `cancelled_at` if `attempts >= 5`. Parallel wrong guesses are all counted.

## 5.5 `AuditLogService`

| Method | Steps |
|---|---|
| `record(action, actor, miner, oldValues, newValues, ip)` | New `MinerAuditLog` with action, miner id, old/new JSON, IP; `actor()->associate($actor)` sets `actor_type` + `actor_id`; save. Called **inside the caller's transaction**, so a change never exists without its audit row |
| `paginate(filters)` | Optional `miner_id`, `action` filters; newest first; cursor pagination, 20 |

## 5.6 `MinerStatusService`

Timeouts from `config/miners.php` to `polling` (env `MINER_POLL_CONNECT_TIMEOUT`=3, `MINER_POLL_TIMEOUT`=5), read once in the constructor.

### `poll(miner)`
1. `statusUrl()`: `http://{ip}:{port}/status`; IPv6 host wrapped in brackets.
2. `GET` with `connectTimeout(3s)` (open the connection), `timeout(5s)` (whole request, connect included, so 5s at most), `withoutRedirecting()`, `acceptJson()`.
3. Outcomes:

| Device behaviour | Result | Log reason |
|---|---|---|
| Can't connect / too slow | `unreachable` | `connection failed or timed out` |
| Address the client can't use | `unreachable` | `invalid device address` |
| Any non-2xx (500, 404, **redirect**) | `unreachable` | `HTTP {code}` |
| 2xx but invalid JSON / no `status` / not a string / unknown / `"unreachable"` | `unreachable` | `invalid response body` |
| 2xx with `status` exactly `online` or `offline` | that status saved | logged as "Miner poll succeeded" with the status |

### Private helpers
| Method | Steps |
|---|---|
| `reportedStatus(response)` | Read `status` from JSON; must be a string; must map to `MinerStatus::Online` or `Offline` (`MinerStatus::reportable()`); otherwise `null` |
| `markReported(miner, url, status)` | Save the reported status; `Log::channel('miners')->info('Miner poll succeeded', {miner_id, url, status})` |
| `markUnreachable(miner, url, reason, detail)` | Save `unreachable`; `Log::channel('miners')->warning('Miner poll failed', {miner_id, url, reason, detail})` to `storage/logs/miners-YYYY-MM-DD.log` |
| `saveStatus(miner, status)` | Set only `status` and save, so only that column is written, so a pool change saved at the same moment is never overwritten |

**Never broken data:** the only values that reach `miners.status` are `online`/`offline` from a validated answer, or our own `unreachable`. Device errors are handled here and never thrown, so the job never fails because a device is bad.
