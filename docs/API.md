# API reference

Related: [PRD](PRD.md), [Implementation plan](IMPLEMENTATION-PLAN.md), [Implementation docs](implementation/README.md), [Development setup](DEVELOPMENT.md).

Base URL: `http://localhost:8000/api`

All requests and responses are JSON. Send `Accept: application/json` and, for requests with a body, `Content-Type: application/json`.

Dates are in Dubai time with the offset, for example `2026-12-01T12:37:43+04:00` (`APP_TIMEZONE=Asia/Dubai`).

The Postman collection with every request below is in `docs/postman/miner-control.postman_collection.json`.

## Contents

- [Authentication](#authentication)
- [Responses and errors](#responses-and-errors)
- [Rate limits](#rate-limits)
- Admin API: [Auth](#admin-auth), [Customers](#customers), [Miners](#miners), [Assignment](#assignment), [Audit logs](#audit-logs)
- Customer API: [Auth](#customer-auth), [My miners](#my-miners), [Pool change](#pool-change)
- [Fake device](#fake-device)

---

## Authentication

Admins and customers are separate accounts with separate endpoints: `/api/admin/...` and `/api/customer/...`.

Logging in returns two tokens:

| Token | Lifetime | Used for |
|---|---|---|
| `access_token` | 15 minutes | Every API call: `Authorization: Bearer <access_token>` |
| `refresh_token` | 7 days | Only `POST /refresh`, to get a new pair when the access token expires |

- A refresh token can be used once. Refreshing returns a new access token and a new refresh token, and the old ones stop working.
- An admin token only works on `/api/admin/...` and a customer token only on `/api/customer/...`. Using the wrong one returns `403`.
- Logout ends that login (both tokens). Other devices stay logged in.

Demo accounts (password `password`): `admin@example.com`, `alice@example.com`, `bob@example.com`.

## Responses and errors

One item:
```json
{ "data": { "id": 1, "...": "..." } }
```

A list with page numbers (customers, a customer's own miners):
```json
{
  "data": [ { "id": 1 } ],
  "links": { "first": "...?page=1", "last": "...?page=1", "prev": null, "next": null },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 2, "...": "..." }
}
```

A list with a cursor (admin miner list, audit logs). To get the next page, call the same URL with `?cursor=<meta.next_cursor>`:
```json
{
  "data": [ { "id": 1 } ],
  "links": { "first": null, "last": null, "prev": null, "next": "...?cursor=eyJpZCI6MjB9" },
  "meta": { "path": "...", "per_page": 20, "next_cursor": "eyJpZCI6MjB9", "prev_cursor": null }
}
```

Errors:

| Status | When | Body |
|---|---|---|
| 401 | No token, expired token, wrong login, refresh token already used | `{"message": "Unauthenticated."}`, `{"message": "Invalid credentials."}` or `{"message": "Invalid refresh token."}` |
| 403 | Valid token of the wrong kind | `{"message": "Invalid ability provided."}` |
| 404 | The item doesn't exist, or it isn't yours | `{"message": "Not found."}` |
| 409 | Deleting a customer who still owns miners | `{"message": "This customer still has miners. Unassign them first."}` |
| 422 | Validation failed | `{"message": "...", "errors": {"field": ["..."]}}` |
| 422 | Confirmation code wrong, expired, used or cancelled | `{"message": "The confirmation code is invalid or has expired."}` |
| 429 | Too many requests | `{"message": "Too Many Attempts."}`, with a `Retry-After` header (seconds until the next try) |

These error bodies contain only the message; no file, line or stack trace is ever returned for them.

## Rate limits

| Endpoint | Limit |
|---|---|
| `POST /admin/login`, `POST /customer/login` | 8 per minute per email and IP, 30 per minute per IP |
| `POST /admin/refresh`, `POST /customer/refresh` | 15 per minute per account, 450 per minute per IP |
| `POST /customer/miners/{id}/pool-change` and `.../confirm` | 8 per minute per customer (shared), 90 per minute per IP |
| `POST /customer/miners/{id}/pool-change` | Also 8 per hour and 15 per day per customer |

---

# Admin API

All admin endpoints except login and refresh need `Authorization: Bearer <admin access_token>`.

## Admin auth

### `POST /admin/login`

Log in as an admin.

Body:
```json
{ "email": "admin@example.com", "password": "password" }
```

`200 OK`:
```json
{
  "data": { "id": 1, "name": "Facility Admin", "email": "admin@example.com" },
  "token_type": "Bearer",
  "access_token": "1|Xk3...",
  "access_token_expires_at": "2026-12-01T14:15:00+04:00",
  "refresh_token": "2|p9Q...",
  "refresh_token_expires_at": "2026-12-08T14:00:00+04:00"
}
```

Errors: `401` wrong email or password (same message for both), `422` missing fields, `429`.

### `POST /admin/refresh`

Get a new token pair. Send the **refresh token** as the Bearer token. No body.

`200 OK`: same shape as login. The refresh token you sent no longer works.

Errors: `401` refresh token expired or already used, `403` an access token or a customer token was sent, `429`.

### `POST /admin/logout`

End this login. Both of its tokens are deleted.

`204 No Content`.

## Customers

### `GET /admin/customers`

List customers, 20 per page, with how many miners each one owns.

| Query | Description |
|---|---|
| `search` | Optional. Start of the name or email, e.g. `ali` |
| `page` | Page number |

`200 OK`:
```json
{
  "data": [
    { "id": 1, "name": "Alice Customer", "email": "alice@example.com", "miners_count": 2, "created_at": "2026-12-01T13:00:00+04:00" }
  ],
  "links": { "...": "..." },
  "meta": { "current_page": 1, "total": 1, "...": "..." }
}
```

### `POST /admin/customers`

Create a customer.

Body:
```json
{ "name": "Carol Customer", "email": "carol@example.com", "password": "password" }
```

| Field | Rules |
|---|---|
| `name` | Required, max 255 |
| `email` | Required, valid email, max 255, not used by another customer |
| `password` | Required, 8 to 255 characters |

`201 Created`:
```json
{ "data": { "id": 3, "name": "Carol Customer", "email": "carol@example.com", "miners_count": 0, "created_at": "2026-12-01T13:30:00+04:00" } }
```

Errors: `422`.

### `GET /admin/customers/{id}`

One customer. `200 OK` with the same fields as above. `404` if it doesn't exist.

### `PUT /admin/customers/{id}`

Update a customer.

Body:
```json
{ "name": "Alice Customer", "email": "alice@example.com", "password": "new-password" }
```

`name` and `email` are required (same rules as create; the email may stay the customer's own). `password` is optional, 8 to 255 characters. Leave it out to keep the current password. Setting a new password logs the customer out on every device.

`200 OK` with the customer. Errors: `404`, `422` (email used by another customer).

### `DELETE /admin/customers/{id}`

Delete a customer and their tokens.

`204 No Content`. Errors: `404`, `409` if the customer still owns miners (unassign them first).

## Miners

### `GET /admin/miners`

List all miners, 20 per page (cursor), with their owner.

| Query | Description |
|---|---|
| `status` | Optional. `online`, `offline` or `unreachable` |
| `customer_id` | Optional. Only this customer's miners |
| `unassigned` | Optional. `1` = only miners without an owner |
| `cursor` | Next page, from `meta.next_cursor` |

`200 OK`:
```json
{
  "data": [
    {
      "id": 1,
      "ip": "172.28.0.50",
      "port": 9000,
      "pool_url": "stratum+tcp://pool.example.com:3333",
      "worker_name": "alice.rig1",
      "status": "online",
      "customer_id": 1,
      "customer": { "id": 1, "name": "Alice Customer", "email": "alice@example.com" },
      "created_at": "2026-12-01T13:00:00+04:00",
      "updated_at": "2026-12-01T13:05:00+04:00"
    }
  ],
  "links": { "...": "..." },
  "meta": { "per_page": 20, "next_cursor": null, "prev_cursor": null }
}
```

Errors: `422` when `status` is not `online`, `offline` or `unreachable`, `customer_id` is not a number or `unassigned` is not a boolean.

### `POST /admin/miners`

Register a miner installed in the facility.

Body:
```json
{ "ip": "172.28.0.50", "port": 9005, "customer_id": 1 }
```

| Field | Rules |
|---|---|
| `ip` | Required, IPv4 or IPv6. The `ip` and `port` pair must not be registered already |
| `port` | Required, 1 to 65535 |
| `customer_id` | Optional. If given, the miner is assigned to this customer (written to the audit log) |

`pool_url` and `worker_name` can't be set here. Only the owner sets them, through the pool change.

`201 Created` with the miner. Errors: `422` (invalid IP/port, address already registered, unknown customer).

### `GET /admin/miners/{id}`

One miner with its owner. `200 OK`. `404` if it doesn't exist.

### `PUT /admin/miners/{id}`

Change where the miner is reachable.

Body:
```json
{ "ip": "172.28.0.50", "port": 9006 }
```

Only `ip` and `port` can change. `200 OK` with the miner. Errors: `404`, `422` (the address belongs to another miner).

### `DELETE /admin/miners/{id}`

Delete a miner. All its pending pool changes are deleted too (open, confirmed or cancelled); its audit log rows are kept.

`204 No Content`. Errors: `404`.

## Assignment

### `PATCH /admin/miners/{id}/assign`

Give a miner to a customer.

Body:
```json
{ "customer_id": 1 }
```

- Writes a `miner_assigned` row to the audit log.
- Any open pool-change code of the previous owner stops working.

`200 OK` with the miner. Errors: `404` miner, `422` unknown customer.

### `PATCH /admin/miners/{id}/unassign`

Take a miner away from its customer. No body.

- Writes a `miner_unassigned` row to the audit log.
- Any open pool-change code stops working.
- The old owner gets `404` on this miner from now on.

`200 OK` with the miner (`customer_id: null`). Errors: `404` miner.

## Audit logs

### `GET /admin/audit-logs`

Every recorded change, newest first, 20 per page (cursor).

| Query | Description |
|---|---|
| `miner_id` | Optional. Only this miner |
| `action` | Optional. `pool_changed`, `miner_assigned` or `miner_unassigned` |
| `cursor` | Next page |

`200 OK`:
```json
{
  "data": [
    {
      "id": 3,
      "action": "pool_changed",
      "actor_type": "customer",
      "actor_id": 1,
      "miner_id": 1,
      "old_values": { "pool_url": "stratum+tcp://pool.example.com:3333", "worker_name": "alice.rig1" },
      "new_values": { "pool_url": "stratum+tcp://btc.newpool.com:3333", "worker_name": "alice.rig1" },
      "ip": "172.28.0.1",
      "created_at": "2026-12-01T13:12:00+04:00"
    }
  ],
  "links": { "...": "..." },
  "meta": { "per_page": 20, "next_cursor": null, "prev_cursor": null }
}
```

| Field | Meaning |
|---|---|
| `actor_type`, `actor_id` | Who made the change: an `admin` (assign/unassign) or a `customer` (pool change) |
| `miner_id` | Which miner |
| `old_values`, `new_values` | Values before and after |
| `ip` | IP address of the request |
| `created_at` | When |

---

# Customer API

All customer endpoints except login and refresh need `Authorization: Bearer <customer access_token>`. A customer only ever sees their own miners. Another customer's miner returns `404`.

## Customer auth

### `POST /customer/login`

Body:
```json
{ "email": "alice@example.com", "password": "password" }
```

`200 OK`:
```json
{
  "data": { "id": 1, "name": "Alice Customer", "email": "alice@example.com", "created_at": "2026-12-01T13:00:00+04:00" },
  "token_type": "Bearer",
  "access_token": "3|aB7...",
  "access_token_expires_at": "2026-12-01T14:15:00+04:00",
  "refresh_token": "4|Zt2...",
  "refresh_token_expires_at": "2026-12-08T14:00:00+04:00"
}
```

Errors: `401`, `422`, `429`.

### `POST /customer/refresh`

Same as the admin refresh, with the customer's refresh token.

### `POST /customer/logout`

`204 No Content`.

## My miners

### `GET /customer/miners`

The logged-in customer's miners, 20 per page.

`200 OK`:
```json
{
  "data": [
    {
      "id": 1,
      "ip": "172.28.0.50",
      "port": 9000,
      "pool_url": "stratum+tcp://pool.example.com:3333",
      "worker_name": "alice.rig1",
      "status": "online",
      "customer_id": 1,
      "created_at": "2026-12-01T13:00:00+04:00",
      "updated_at": "2026-12-01T13:05:00+04:00"
    }
  ],
  "links": { "...": "..." },
  "meta": { "current_page": 1, "total": 2, "...": "..." }
}
```

### `GET /customer/miners/{id}`

One of your miners. `200 OK`. `404` if it doesn't exist or belongs to someone else.

## Pool change

Changing where a miner sends its work (and so who gets paid) takes two steps.

### Step 1: `POST /customer/miners/{id}/pool-change`

Body:
```json
{ "pool_url": "stratum+tcp://btc.newpool.com:3333", "worker_name": "alice.rig1" }
```

| Field | Rules |
|---|---|
| `pool_url` | Required, format `stratum+tcp://host:port`, max 255 |
| `worker_name` | Required, letters, numbers, `.`, `_`, `-`, max 64 |

Nothing on the miner changes yet. A 6-digit code is emailed to the customer, together with the requested pool and worker. Locally the email arrives in Mailpit at `http://localhost:8025`. A new request cancels the previous code for the same miner.

`202 Accepted`:
```json
{
  "data": {
    "id": 1,
    "miner_id": 1,
    "new_pool_url": "stratum+tcp://btc.newpool.com:3333",
    "new_worker_name": "alice.rig1",
    "expires_at": "2026-12-01T13:22:00+04:00",
    "message": "A confirmation code was sent to your email."
  }
}
```

Errors: `404` not your miner, `422` invalid pool URL or worker name, `429`.

### Step 2: `POST /customer/pool-changes/{id}/confirm`

`{id}` is the `data.id` from step 1.

Body:
```json
{ "code": "482913" }
```

The change is applied and written to the audit log.

`200 OK` with the updated miner:
```json
{
  "data": {
    "id": 1,
    "ip": "172.28.0.50",
    "port": 9000,
    "pool_url": "stratum+tcp://btc.newpool.com:3333",
    "worker_name": "alice.rig1",
    "status": "online",
    "customer_id": 1,
    "created_at": "2026-12-01T13:00:00+04:00",
    "updated_at": "2026-12-01T13:13:00+04:00"
  }
}
```

Errors:

| Status | Reason |
|---|---|
| 404 | The pending change isn't yours, or the miner is no longer yours |
| 422 | `code` missing or not exactly 6 digits |
| 422 | Code wrong, older than 10 minutes, already used, or cancelled (newer request, miner reassigned, or 5 wrong codes) |
| 429 | Too many attempts |

---

## Fake device

Local stand-in for the miners' device API. Not part of the API above.

### `GET http://localhost:9000/status`

Port 9000 always answers `online` and port 9001 always `offline`; ports 9002 to 9009 answer with a random behaviour. Add `?mode=` to force one on any port:

| `mode` | Answer |
|---|---|
| `online`, `offline` | `{"status": "online", "hashrate_ths": 104}` |
| `timeout` | Waits 7 seconds |
| `error` | HTTP 500 |
| `broken_json` | `{"status": "onl` |
| `missing_status` | `{"uptime": 12345}` |
| `unknown_status` | `{"status": "exploding"}` |

Inside Docker the device is at `172.28.0.50`, ports 9000 to 9009. Every 5 minutes the system polls each miner at `http://{ip}:{port}/status`. Only a valid `online` or `offline` answer is saved. Anything else sets the miner to `unreachable`.
