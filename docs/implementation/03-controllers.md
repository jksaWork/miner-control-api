# 3. Controllers

Part of the [implementation docs](README.md). Related: [PRD](../PRD.md), [API reference](../API.md).

Folder: `app/Http/Controllers/` (`Admin/` and `Customer/`).

**Responsibility of every controller (the same everywhere):**
1. Receive an already-validated request (FormRequest) and the authenticated account (`$request->user()`).
2. Read the input into named variables.
3. Call **one** service method.
4. Wrap the result in an API Resource and return it with the right status code.

Controllers have no queries or business rules. Services are injected through the constructor (`$customerService`, `$minerService`, ...) and the 201 and 202 status codes use named constants (`Response::HTTP_CREATED`, `Response::HTTP_ACCEPTED`); 204 responses use `response()->noContent()`.

---

## 3.1 `Admin\AdminAuthController`
Service: `AuthService $authService`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `login(LoginRequest)` | `POST /api/admin/login` | `email`, `password` | `authService->loginAdmin($email, $password)` to `['account', 'tokens']`. Builds `AdminResource` and adds the tokens next to `data` with `additional()` | 200 `{data: {id, name, email}, token_type, access_token, access_token_expires_at, refresh_token, refresh_token_expires_at}`; 401 wrong credentials; 429 |
| `refresh(Request)` | `POST /api/admin/refresh` (Bearer = admin **refresh** token) | - | `authService->refresh($admin)` returns a new token pair; the sent refresh token stops working | 200 same shape as login; 401 used/expired; 403 wrong token type |
| `logout(Request)` | `POST /api/admin/logout` | - | `authService->logout($admin)` deletes this session's two tokens | 204 |

## 3.2 `Customer\AuthController`
Same as 3.1 for customers: `loginCustomer()`, `CustomerResource`, routes under `/api/customer`, refresh needs a **customer** refresh token.

## 3.3 `Admin\CustomerController`
Service: `CustomerService $customerService`, Routes: `apiResource('customers')`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `index(IndexCustomersRequest)` | `GET /customers?search=` | optional `search` | `customerService->paginate($search)` (prefix search, 20/page, `miners_count`) | 200 list + `links` + `meta` (page numbers, total) |
| `store(StoreCustomerRequest)` | `POST /customers` | `name`, `email`, `password` | `customerService->create($data)` | **201** `CustomerResource`; 422 duplicate email / short password |
| `show(int $customer)` | `GET /customers/{id}` | id | `customerService->find($customer)` | 200; 404 |
| `update(UpdateCustomerRequest, int $customer)` | `PUT /customers/{id}` | `name`, `email`, optional `password` | `customerService->update($customer, $data)` (a new password deletes all their tokens) | 200; 404; 422 |
| `destroy(int $customer)` | `DELETE /customers/{id}` | id | `customerService->delete($customer)` | **204**; **409** if the customer owns miners; 404 |

## 3.4 `Admin\MinerController`
Service: `MinerService $minerService`, Routes: `apiResource('miners')`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `index(IndexMinersRequest)` | `GET /miners?status=&customer_id=&unassigned=` | optional filters | `minerService->paginateAll($filters)`: cursor pagination, owners eager-loaded | 200 list with `meta.next_cursor` (no total) |
| `store(StoreMinerRequest)` | `POST /miners` | `ip`, `port`, optional `customer_id` | `minerService->register($data, $admin, $clientIp)`: with an owner it is also an audited assignment | **201** `MinerResource`; 422 (bad ip/port, duplicate ip:port, unknown customer) |
| `show(int $miner)` | `GET /miners/{id}` | id | `minerService->find($miner)` | 200 with `customer` summary; 404 |
| `update(UpdateMinerRequest, int $miner)` | `PUT /miners/{id}` | `ip`, `port` only | `minerService->update($miner, $data)` | 200; 404; 422 if the new ip:port belongs to another miner |
| `destroy(int $miner)` | `DELETE /miners/{id}` | id | `minerService->delete($miner)` (pending changes cascade, audit rows kept) | **204**; 404 |

`pool_url` / `worker_name` sent here are ignored: they are not in the FormRequests.

## 3.5 `Admin\MinerAssignmentController`
Service: `MinerService $minerService`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `assign(AssignMinerRequest, int $miner)` | `PATCH /miners/{id}/assign` | `customer_id` | `minerService->assign($miner, $customerId, $admin, $clientIp)`: cancels open pool-change codes, writes `miner_assigned` audit | 200 `MinerResource`; 422 unknown customer; 404 |
| `unassign(Request, int $miner)` | `PATCH /miners/{id}/unassign` | - | `minerService->unassign($miner, $admin, $clientIp)`: same, `miner_unassigned` | 200; 404 |

## 3.6 `Admin\AuditLogController`
Service: `AuditLogService $auditLogService`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `index(IndexAuditLogsRequest)` | `GET /audit-logs?miner_id=&action=` | optional filters | `auditLogService->paginate($filters)`: newest first, cursor pagination | 200 list of `AuditLogResource` |

## 3.7 `Customer\MinerController`
Service: `MinerService $minerService`

| Method | Route | Logic | Output |
|---|---|---|---|
| `index(Request)` | `GET /api/customer/miners` | `minerService->paginateForCustomer($customer)`: only own miners | 200 list |
| `show(Request, int $miner)` | `GET /api/customer/miners/{id}` | `minerService->findForCustomer($customer, $miner)` | 200; **404 if not theirs** |

## 3.8 `Customer\PoolChangeController` (the core of the task)
Service: `PoolChangeService $poolChangeService`

| Method | Route | Input | Logic | Output |
|---|---|---|---|---|
| `request(RequestPoolChangeRequest, int $miner)` | `POST /miners/{id}/pool-change` | `pool_url`, `worker_name` | `poolChangeService->requestChange($customer, $miner, $data)`: saves a pending change, queues the code email. **Nothing on the miner changes yet** | **202** `PendingPoolChangeResource {id, miner_id, new_pool_url, new_worker_name, expires_at, message}`; 404 not theirs; 422; 429 |
| `confirm(ConfirmPoolChangeRequest, int $pendingChange)` | `POST /pool-changes/{id}/confirm` | `code` (6 digits) | `poolChangeService->confirmChange($customer, $pendingChange, $code, $clientIp)`: applies the change + audit row in one transaction | 200 updated `MinerResource`; **422** wrong/expired/used/cancelled code; 404 not theirs; 429 |

---

## 3.9 Example (style used in every controller)

```php
public function store(StoreCustomerRequest $request): JsonResponse
{
    $data = $request->validated();

    $customer = $this->customerService->create($data);
    $customerResource = new CustomerResource($customer);

    return $customerResource->response()->setStatusCode(Response::HTTP_CREATED);
}
```

Login adds the tokens next to `data` (they are not part of the account resource):

```php
$login = $this->authService->loginAdmin($email, $password);

$adminResource = new AdminResource($login['account']);
$adminResource->additional($login['tokens']); // tokens go next to "data", not inside it

return $adminResource->response();
```
