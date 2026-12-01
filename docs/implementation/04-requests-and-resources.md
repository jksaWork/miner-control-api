# 4. Requests (input) and Resources (output)

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

## 4.1 Form Requests: `app/Http/Requests/`

Every endpoint with input has its own class. Validation failure gives **422** with field errors; the controller never runs. Controllers only use `$request->validated()`, so any field not listed here is dropped (this is what stops an admin from sending `pool_url`).

`authorize()` returns `true` everywhere: access is already enforced by route middleware (token + ability). `LoginRequest` is public and protected by the `login` rate limiter instead.

| Class | Endpoint | Rules | Why |
|---|---|---|---|
| `LoginRequest` | both `/login` | `email` required, string, email, max 255; `password` required, string, max 255 | Basic shape; credentials are checked in `AuthService` |
| `Admin\IndexCustomersRequest` | `GET /customers` | `search` nullable string max 255 | Bounded search text |
| `Admin\StoreCustomerRequest` | `POST /customers` | `name` required, string, max 255; `email` required, string, email, max 255, **unique in `customers`**; `password` required, string, min 8, max 255 | No duplicate accounts; minimum password strength |
| `Admin\UpdateCustomerRequest` | `PUT /customers/{id}` | same, email unique **ignoring this customer**; `password` nullable, string, min 8, max 255 | Empty password = keep the current one |
| `Admin\IndexMinersRequest` | `GET /miners` | `customer_id` nullable integer; `status` nullable, `Rule::enum(MinerStatus)`; `unassigned` nullable boolean | Unknown status gives 422 instead of an empty list |
| `Admin\StoreMinerRequest` | `POST /miners` | `ip` required, `ip` (IPv4 or IPv6), **unique together with `port`**, `port` required, integer, 1–65535; `customer_id` nullable, integer, exists in `customers` | One record per device; no pool fields accepted |
| `Admin\UpdateMinerRequest` | `PUT /miners/{id}` | `ip` + `port` as above, unique **ignoring this miner** | Can't move onto another device's address |
| `Admin\AssignMinerRequest` | `PATCH /miners/{id}/assign` | `customer_id` required, exists in `customers` | Only an existing customer can own a miner |
| `Admin\IndexAuditLogsRequest` | `GET /audit-logs` | `miner_id` nullable int, `action` `Rule::enum(AuditAction)` | Valid filters only |
| `Customer\RequestPoolChangeRequest` | `POST /miners/{id}/pool-change` | `pool_url` required, max 255, regex `stratum+tcp://host:port`, `worker_name` required, max 64, letters/digits/`.`/`_`/`-` | Never save a broken pool address; custom messages explain the format |
| `Customer\ConfirmPoolChangeRequest` | `POST /pool-changes/{id}/confirm` | `code` required, exactly 6 digits | Code format |

The `ip`+`port` uniqueness is also a DB unique index. If two requests race past the rule, `MinerService` turns the DB error into the same 422.

## 4.2 API Resources: `app/Http/Resources/`

Every response goes through a Resource. A model is never returned directly, so hidden columns (`password`, `code_hash`) can't leak. Single item: `{ "data": {...} }`. List: `{ "data": [...], "links": {...}, "meta": {...} }`.

| Resource | Fields | Used by |
|---|---|---|
| `AdminResource` | `id, name, email` | Admin login/refresh (tokens added beside `data`) |
| `CustomerResource` | `id, name, email, miners_count` (only when counted), `created_at` | Customer management, customer login/refresh |
| `MinerResource` | `id, ip, port, pool_url, worker_name, status, customer_id, customer {id,name,email}` (only when the owner is loaded = admin endpoints), `created_at, updated_at` | All miner endpoints, confirm response |
| `PendingPoolChangeResource` | `id, miner_id, new_pool_url, new_worker_name, expires_at, message`: **never the code or its hash** | Pool-change request (202) |
| `AuditLogResource` | `id, action, actor_type, actor_id, miner_id, old_values, new_values, ip, created_at` | Audit log list |

## 4.3 Pagination shapes

| List | Type | `meta` |
|---|---|---|
| Customers (admin), own miners (customer) | Page numbers (`paginate(20)`) | `current_page`, `total`, ... |
| Miners (admin), audit logs | **Cursor** (`cursorPaginate(20)`): tables that grow without limit | `next_cursor`, `prev_cursor` (pass `?cursor=...`) |

Cursor pagination seeks by `id`, so page 1,000 is as fast as page 1 and there is no `COUNT(*)`.
