# Implementation docs

Miner Control API, built with Laravel 12, PHP 8.3, MySQL 8.4 and Docker.

Related: [PRD](../PRD.md), [Implementation plan](../IMPLEMENTATION-PLAN.md), [API reference](../API.md), [Development setup](../DEVELOPMENT.md).

| # | Document | Contents |
|---|---|---|
| 1 | [Database](01-database.md) | Tables, fields, indexes, seeders |
| 2 | [Routes, auth and security](02-routes-auth-security.md) | Routes, tokens, rate limits, error responses |
| 3 | [Controllers](03-controllers.md) | Each controller and what its methods do |
| 4 | [Requests and resources](04-requests-and-resources.md) | Validation rules and JSON responses |
| 5 | [Services](05-services.md) | Business logic |
| 6 | [Jobs, queues, scheduler, mail](06-jobs-queue-scheduler.md) | Miner polling, queued mail, workers, fake device |
| 7 | [Models, enums, exceptions, config](07-models-config.md) | Models and configuration values |
| 8 | [Tests](08-tests.md) | Test scenarios and results |

## Overview

There are two kinds of users:

- **Admins** manage customers and miners, assign miners to customers and read the audit log.
- **Customers** see their own miners and change a miner's pool URL and worker name.

### Changing a pool

```
POST /api/customer/miners/{id}/pool-change   {pool_url, worker_name}
  miner must belong to the customer, otherwise 404
  a pending change is saved and a 6-digit code is emailed       -> 202

POST /api/customer/pool-changes/{id}/confirm  {code}
  code must be right, not expired, not used, not cancelled
  customer must still own the miner
  miner update + audit row in one transaction                   -> 200
```

### Polling

```
every 5 minutes: miners:poll
  one PollMinerStatus job per miner (unique per miner, queue "polling")
  GET http://{ip}:{port}/status   (3s to connect, 5s in total, no redirects)
  "online" or "offline" from a valid answer is saved and logged
  anything else is saved as "unreachable" and logged with the reason
```

### Layers

```
Route (auth:sanctum + abilities + throttle) -> FormRequest -> Controller -> Service -> Model
                                                               |
                                                          API Resource -> JSON
```
