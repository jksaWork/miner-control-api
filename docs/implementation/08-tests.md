# 8. Tests and results

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

## 8.1 Latest run

| | |
|---|---|
| Command | `docker compose exec app php artisan test` |
| Date | 2026-11-30 23:32 UTC |
| Environment | Docker, PHP 8.3.37, Laravel 12.74.0, SQLite in memory |
| **Result** | **82 passed, 0 failed (417 assertions)** |
| Duration | 35.89 s |
| Code style | `./vendor/bin/pint --test`: pass |

| Test file | Scenarios | Tests | Result |
|---|---|---|---|
| `Admin/AdminAuthTest` | A1–A10 | 11 | Pass |
| `Admin/CustomerManagementTest` | C1–C10 | 11 | Pass |
| `Admin/MinerAssignmentTest` | S1–S5 | 5 | Pass |
| `Admin/MinerManagementTest` | M1–M9 | 10 | Pass |
| `Auth/TokenRefreshTest` | R1–R9 | 9 | Pass |
| `Customer/PoolChangeConfirmationTest` | P1–P12 | 14 | Pass |
| `Customer/PoolChangeOwnershipTest` (required) | O1–O5 | 5 | Pass |
| `Jobs/PollMinerStatusTest` (required) | J1–J14 | 17 | Pass |
| **Total** | | **82** | **82/82 pass** |

## 8.2 How the tests are built

- Feature tests: HTTP requests through the whole stack, except the polling tests, which run the job and the commands directly. `RefreshDatabase`, SQLite in memory (`phpunit.xml` forces it, so the dev MySQL is never touched).
- Data from factories only: `Admin::factory()`, `Customer::factory()`, `Miner::factory()->assignedTo($customer)->withPool()`.
- Fakes: `Mail::fake()` (read the code from the queued email), `Http::fake()` (device answers), `Queue::fake()` (dispatch), `$this->travel()` (expiry, rate-limit windows).
- Tests check the response and, where data changes, the database. Style: arrange, act, assert, one assertion per line.
- The `miners` log channel goes to a null handler in tests.

## 8.3 Every scenario

### Authentication: `AdminAuthTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| A1 | Admin logs in | 200, access + refresh token, abilities `admin` / `admin-refresh` | Pass |
| A1 (customer) | Customer logs in | 200, abilities `customer` / `customer-refresh` | Pass |
| A2 | Wrong password | 401, no token created | Pass |
| A3 | Customer uses admin login | 401, same message | Pass |
| A4 | Customer token on admin route | 403, body only `{"message": "Invalid ability provided."}` even with debug on | Pass |
| A5 | Admin token on customer route | 403 | Pass |
| A6 | No token | 401 | Pass |
| A7 | Access token after 16 min | 401 | Pass |
| A8 | Logout, then reuse access or refresh token | 401 both | Pass |
| A9 | One login over the per-account limit (8 a minute, same email) | 429, body only `{"message": "Too Many Attempts."}` even with debug on, `Retry-After` header | Pass |
| A10 | One login over the per-IP limit (30 a minute, different emails) | 429 | Pass |

### Refresh tokens: `TokenRefreshTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| R1 | Admin refresh | New pair; new access token works | Pass |
| R2 | Customer refresh | New pair; new access token works | Pass |
| R3 | Same refresh token twice | second call 401, old access token 401 | Pass |
| R4 | Refresh token calls the API | 403 | Pass |
| R5 | Access token calls `/refresh` | 403 | Pass |
| R6 | Customer refresh token on admin `/refresh` | 403, nothing issued | Pass |
| R7 | Refresh token after 8 days | 401 | Pass |
| R8 | Logout on phone | Laptop still works and refreshes | Pass |
| R9 | One refresh over the per-account limit (15 a minute) | 429; another customer still refreshes | Pass |

### Customer management: `CustomerManagementTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| C1 | Create customer | 201, password hashed, no admin created | Pass |
| C2 | Duplicate email / short password | 422 | Pass |
| C3 | List with search | Matching only, paginated, `miners_count` | Pass |
| C4 | Show + update without password | 200, password unchanged | Pass |
| C5 | Unknown id on show/update/delete | 404 `Not found.` | Pass |
| C6 | Delete customer with miners | 409, kept | Pass |
| C7 | Delete customer without miners | 204, tokens removed | Pass |
| C8 | Password never in responses | absent | Pass |
| C9 | New password | All tokens deleted; name-only update keeps them | Pass |
| C10 | Search `ali` / `smith` / `%` | Prefix only; `%` literal | Pass |

### Miner management: `MinerManagementTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| M1 | Register without owner | 201, unassigned, offline, no audit | Pass |
| M2 | Register with owner | 201 + `miner_assigned` audit (actor admin) | Pass |
| M3 | Bad IP / port 70000 | 422 | Pass |
| M4 | Admin sends `pool_url` / `worker_name` | Ignored on register and update | Pass |
| M5 | Update ip/port | Saved | Pass |
| M6 | Filters unassigned / customer / status / bad status | Matching / 422 | Pass |
| M7 | Delete miner | Pending changes gone, audit kept | Pass |
| M8 | Duplicate ip:port on register / update | 422; other port allowed; own address allowed | Pass |
| M9 | 21 miners, list | 20 + `next_cursor`, no `total`; page 2 = 1; audit log cursor meta | Pass |

### Assignment: `MinerAssignmentTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| S1 | Assign | Owner set; audit: admin, `{customer_id:null}` to `{customer_id:N}`, IP | Pass |
| S2 | Missing / unknown customer | 422, nothing changes | Pass |
| S3 | Reassign while old owner has a code | Code cancelled gives 422; pool unchanged | Pass |
| S4 | Unassign | Owner null; `miner_unassigned` audit | Pass |
| S5 | Old owner opens miner after unassign | 404 | Pass |

### Ownership: `PoolChangeOwnershipTest` (required by the task)
| ID | Scenario | Expected | Result |
|---|---|---|---|
| O1 | List miners | Only own | Pass |
| O2 | Open another customer's miner | 404 `Not found.` | Pass |
| O3 | Request change on another's miner | 404; no pending row, no email, no audit | Pass |
| O4 | Confirm another's change **with the right code** | 404; miner unchanged; no audit | Pass |
| O5 | Request change on unassigned miner | 404 | Pass |

### Pool change: `PoolChangeConfirmationTest`
| ID | Scenario | Expected | Result |
|---|---|---|---|
| P1 | Request | 202, one email to the owner, miner unchanged | Pass |
| P2 | Bad pool URL / worker name | 422, no email | Pass |
| P3 | Right code | 200; audit row: who, miner, old, new, IP, time | Pass |
| P4 | Wrong code | 422, unchanged | Pass |
| P5 | After 11 min | 422 | Pass |
| P6 | Code twice | 2nd 422; one audit row | Pass |
| P7 | Cancelled change | 422 | Pass |
| P7 (newest code only) | Newer request | Old code 422 | Pass |
| P8 | One request over the per-minute limit (8) | 429 | Pass |
| P9 | DB has only the hash | `Hash::check` ok, not plain | Pass |
| P10 | 5 wrong codes | Cancelled; right code then 422. After 4 wrong, right code works | Pass |
| P11 | One code over the hourly limit (8) | 429 | Pass |
| P12 | Code email | Queued on `mail`, encrypted | Pass |

### Polling job: `PollMinerStatusTest` (required by the task)
| ID | Device answer (faked) | Expected | Result |
|---|---|---|---|
| J1 | `{"status":"online"}` | online; called `http://10.0.0.7:4028/status`; one "Miner poll succeeded" log line | Pass |
| J2 | `{"status":"offline"}` | offline | Pass |
| J3 | Connection failure / timeout | unreachable + one `miners` log warning | Pass |
| J4 | HTTP 500 | unreachable | Pass |
| J5 | Invalid JSON | unreachable | Pass |
| J6 | No `status` | unreachable | Pass |
| J7 | `"exploding"` | unreachable, never saved | Pass |
| device claims unreachable | `"unreachable"` from the device | unreachable (device can't set our value) | Pass |
| status is not a string | `status` not a string | unreachable | Pass |
| J8 | Any failure | Owner, pool, worker untouched | Pass |
| J9 | Same miner dispatched twice | 1 job queued | Pass |
| J10 | `miners:poll` with 5 miners | 5 jobs, one per miner, queue `polling` | Pass |
| J11 | Miner deleted before the job runs | No failed job, no HTTP call | Pass |
| J12 | IPv6 miner | `http://[2001:db8::1]:4028/status` | Pass |
| J13 | HTTP 302 redirect | unreachable, redirect not followed | Pass |
| J14 | Unusable address | unreachable, no crash | Pass |
| - | Job settings guard | unique, tries 1, timeout 10, uniqueFor 300, deleteWhenMissingModels | Pass |
