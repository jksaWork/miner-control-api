# PRD: Miner Control API

| | |
|---|---|
| Owner | Mohammed |
| Status | Built |
| Last updated | 2026-12-01 |

Related: [Implementation plan](IMPLEMENTATION-PLAN.md), [API reference](API.md), [Implementation docs](implementation/README.md), [Development setup](DEVELOPMENT.md).

---

## 1. Problem

Customers host their mining machines in our facility and control them through our API.

- The **pool URL and worker name** decide who gets paid for the mining. If someone else changes them, the customer's earnings go to that person. Changing them must be allowed only for the owner, confirmed a second time, rate limited and recorded in an audit log.
- Each miner's **status** comes from the device's own HTTP API. Devices sometimes time out or answer with broken data. Polling must not pile up while a device is down and must never save broken data.

---

## 2. Requirements

### R1. Models

- `Customer` (the brief's "User") and `Miner`. A miner belongs to one customer, or to nobody while it is not assigned.
- `Admin` is a separate model and table. Admins and customers have no link to each other.
- Miner fields: `customer_id`, `ip`, `port`, `pool_url`, `worker_name`, `status`.
- `status` is `online`, `offline` or `unreachable` (`unreachable` = our poll failed).

Done when:
- `$customer->miners` and `$miner->customer` work.
- The seeder creates 1 admin, 2 customers with 2 miners each, and 1 unassigned miner.

### R2. Change pool URL and worker (owner only, audited)

- A customer changes the `pool_url` and `worker_name` of one of their miners.
- Only the owner can do it. Miners are always loaded through `$customer->miners()`, so another customer's miner returns `404`, the same as a miner that doesn't exist.
- Validation:
  - `pool_url`: required, format `stratum+tcp://host:port`, max 255 characters.
  - `worker_name`: required, letters, numbers, `.`, `_`, `-`, max 64 characters.
- Every applied change writes one row to `miner_audit_logs`:

| Required | Column |
|---|---|
| Who | `actor_type` + `actor_id` |
| Which miner | `miner_id` |
| Old value | `old_values` (`pool_url`, `worker_name`) |
| New value | `new_values` (`pool_url`, `worker_name`) |
| IP | `ip` |
| Time | `created_at` |

- The miner update and the audit row are saved in one transaction.

Done when:
- The owner's change updates the miner and writes one audit row with all six values.
- Another customer gets `404`, the miner is unchanged and no audit row is written.
- Invalid input returns `422`.

### R3. Protect the endpoint

1. **Authentication.** Sanctum tokens. Login returns an access token (15 minutes) and a refresh token (7 days). No or expired token returns `401`. Admin and customer tokens only work on their own routes (`403` otherwise).
2. **Rate limiting.** Requesting and confirming share 8 calls per minute per customer and 90 per minute per IP. New codes are limited to 8 per hour and 15 per day per customer. Over the limit returns `429`.
3. **Second confirmation step: emailed code.**
   - Step 1 `POST /api/customer/miners/{id}/pool-change` saves a pending change, emails a 6-digit code and returns `202`. The miner is not changed yet.
   - Step 2 `POST /api/customer/pool-changes/{id}/confirm` with the code applies the change, writes the audit row and returns `200`.
   - The code is stored hashed, is valid for 10 minutes and works once. A new request cancels the previous code. After 5 wrong codes the pending change is cancelled.
   - A wrong, expired, used or cancelled code returns `422`.
   - On confirm, the miner must still belong to the customer.

Done when:
- No token returns `401`; a request over the per-minute limit returns `429`.
- After step 1 the miner is unchanged.
- The right code applies the change and writes the audit row.
- A wrong, expired, used or cancelled code returns `422` and changes nothing.

### R4. Status polling job

- Every 5 minutes the scheduler runs `miners:poll`, which queues one `PollMinerStatus` job per miner.
- No pile-up: the job is unique per miner, so while one is waiting or running for a miner, no second one is queued. It runs once (`tries = 1`); the next round is the retry.
- The HTTP call has a 3-second connect timeout and a 5-second total timeout, and does not follow redirects.
- Only a valid answer with `status` equal to `online` or `offline` is saved. Anything else (timeout, HTTP error, invalid JSON, missing or unknown status) sets the miner to `unreachable`. Every poll, successful or not, writes a line to `storage/logs/miners-YYYY-MM-DD.log` (kept 14 days).

Done when:
- A valid answer is saved.
- A timeout, HTTP 500, invalid JSON, or missing or unknown status sets `unreachable` and nothing from the device is saved.
- Dispatching twice for the same miner queues one job.

### R5. Fake device

- `fake-device/server.php` answers `GET /status` per port: 9000 always `online`, 9001 always `offline`, and 9002 to 9009 a random behaviour: valid `online`/`offline`, a 7-second delay, HTTP 500, invalid JSON, missing `status` or unknown `status`.
- It runs as a Docker service at `172.28.0.50` on ports 9000 to 9009. The seeded miners point to it.
- The tests use `Http::fake()` instead, so each test controls one case.

### R6. Tests

- Ownership: another customer's miner and pending change return `404` and nothing changes; the owner's change only applies with the right code.
- Job failure handling: valid answer, timeout, HTTP 500, invalid JSON, missing or unknown status, no duplicate jobs.

### R7. Admin and customer APIs

- Separate logins for admins and customers (`/api/admin/login`, `/api/customer/login`).
- Admin customer management: list with search and miner count, create, show, update, delete. Delete returns `409` while the customer owns miners. A new password logs the customer out on every device.
- Admin miner management: list with filters, register, show, update (`ip` and `port` only), delete. The same `ip` and `port` can't be registered twice.
- Admin assignment: assign a miner to a customer or unassign it. Both are written to the audit log (`miner_assigned`, `miner_unassigned`) and cancel the miner's open pool-change codes.
- Admin audit log: list with filters by miner and action.
- Admins never set `pool_url` or `worker_name`.
- Customers list and open their own miners and change the pool (R2, R3).

Done when:
- An admin creates a customer, registers a miner and assigns it, and the customer sees it.
- Assign and unassign write audit rows.
- Reassigning cancels the old owner's code (`422`).
- Deleting a customer with miners returns `409`.
- Pool fields sent by an admin are ignored.

---

## 3. Not building

| Item | Reason |
|---|---|
| Dashboard UI | The task asks for an API |
| Self registration, password reset | Customers are created by an admin, admins are seeded |
| Admins changing pools | Only the owner can, through the confirmed flow |
| Real device integration | The fake device stands in for it |

---

## 4. Design decisions

| Decision | Reason |
|---|---|
| Emailed code, not an email link | Email security scanners open links automatically and could confirm a change by themselves. A code works for any API client |
| `404` for other customers' miners | Doesn't reveal which miner IDs exist |
| Code stored hashed, 5 wrong tries, hourly and daily caps | A database leak doesn't expose codes, and guessing is limited to 75 tries a day |
| Update and audit row in one transaction | The audit log is always complete |
| Audit table without foreign keys | History stays when a miner or account is deleted |
| Separate admin and customer tables | An admin account can never be a customer account |
| Short access token plus refresh token | A stolen access token only works for 15 minutes |
| One unique job per miner, `tries = 1` | A dead device only delays its own job and jobs never pile up |
| `unreachable` on any failure | The status is always true and no device data is saved unless it is valid |
| Own daily log for polling | Every poll writes a line every 5 minutes; it stays out of `laravel.log` |

---

## 5. Assumptions

- The device answers `{"status": "online" | "offline"}` at `GET /status`.
- A miner belongs to at most one customer. Unassigned miners are still polled.
- The code is 6 digits, valid 10 minutes, single use, sent by email (Mailpit locally).

---

## 6. Later

- An authenticator app (TOTP) instead of the emailed code.
- A "your pool was changed" email after a confirmed change.
- Polling less often for miners that stay unreachable, and an alert when many go unreachable at once.
- Redis for cache and queue, Supervisor for workers, Nginx with PHP-FPM.
