# Development setup

Everything runs in Docker, so the only thing needed on the machine is Docker Desktop. PHP, Composer and MySQL run inside the containers.

Related: [PRD](PRD.md), [Implementation plan](IMPLEMENTATION-PLAN.md), [API reference](API.md), [Implementation docs](implementation/README.md).

---

## 1. Files

```
miner-control-task/        Laravel project root
├── Dockerfile             PHP 8.3, Composer, pdo_mysql, bcmath, pcntl (one image for every PHP service)
├── docker-compose.yml     app, queue, queue-polling, scheduler, fake-device, mailpit, mysql
└── ...                    Laravel app
```

All `docker compose` commands are run from the project root.

## 2. Services

| Service | Runs | Reachable at |
|---|---|---|
| `app` | `php artisan serve --host=0.0.0.0 --port=8000` | `http://localhost:8000/api` |
| `queue` | `php artisan queue:listen --queue=mail,default --sleep=1` | Sends the code emails |
| `queue-polling` | `php artisan queue:listen --queue=polling --sleep=1` | Runs the `PollMinerStatus` jobs |
| `scheduler` | `php artisan schedule:work` | Runs `miners:poll` every 5 minutes |
| `fake-device` | `php -S` on ports 9000 to 9009 | `http://localhost:9000/status`, inside Docker `172.28.0.50` |
| `mailpit` | `axllent/mailpit` | Inbox at `http://localhost:8025`, SMTP on `mailpit:1025` (host port 1025) |
| `mysql` | MySQL 8.4 | `127.0.0.1:3307`, user `miner`, password `secret`, database `miner_control` |

- The PHP services share one image and mount the project folder, so code changes apply without a rebuild.
- `app`, `queue`, `queue-polling` and `scheduler` start after MySQL passes its health check.
- Inside Docker the services reach each other by name, for example the app connects to `mysql:3306`.
- MySQL data is stored in the `mysql-data` volume and survives `docker compose down`.

## 3. First-time setup

```bash
docker compose build
docker compose run --rm --no-deps app composer install
cp .env.example .env
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d
docker compose exec app php artisan migrate --seed
```

On Linux or macOS, files created in the container should belong to your user. `docker-compose.yml` builds the image with `UID` and `GID` (default 1000), so add your own values (`id -u`, `id -g`) to `.env` as `UID=...` and `GID=...` before `docker compose build`.

## 4. `.env` values

`.env.example` already has the Docker values:

```dotenv
APP_URL=http://localhost:8000
APP_TIMEZONE=Asia/Dubai        # dates are saved and shown in Dubai time

DB_CONNECTION=mysql
DB_HOST=mysql                 # the Docker service name
DB_PORT=3306                  # the port inside Docker
DB_DATABASE=miner_control
DB_USERNAME=miner
DB_PASSWORD=secret

QUEUE_CONNECTION=database
CACHE_STORE=database          # also holds the "one job per miner" locks
MAIL_MAILER=smtp              # the code emails go to Mailpit
MAIL_HOST=mailpit
MAIL_PORT=1025
MAIL_FROM_ADDRESS="no-reply@miner-control.test"

FAKE_DEVICE_IP=172.28.0.50    # seeded miners point here
FAKE_DEVICE_PORT=9000         # first seeded miner port (9000 to 9004) and the fake device port on the host

ACCESS_TOKEN_MINUTES=15
REFRESH_TOKEN_DAYS=7
TRUSTED_PROXIES=              # load balancer IPs; empty locally

MINER_POLL_CONNECT_TIMEOUT=3  # seconds to open the connection to a device
MINER_POLL_TIMEOUT=5          # seconds for the whole poll request, connect included
```

Laravel reads its database settings from `.env`. `docker-compose.yml` only uses the same names (with the defaults `miner_control`, `miner`, `secret`) to create the MySQL database. `phpunit.xml` forces the tests onto SQLite in memory (`force="true"`), so `php artisan test` never touches the MySQL data.

## 5. Fake device and miner addresses

- The fake device has a fixed IP, `172.28.0.50`, on the `miners` Docker network (`172.28.0.0/24`).
- It listens on ports 9000 to 9009, one "device" per port, because every miner needs its own `ip` and `port`.
- The seeded miners use ports 9000 to 9004. New miners can use 9005 to 9009, for example `172.28.0.50:9005`.
- The seeder reads the address from `config/miners.php` (`FAKE_DEVICE_IP`, `FAKE_DEVICE_PORT`). `docker-compose.yml` also uses `FAKE_DEVICE_PORT` as the host port that maps to the device's port 9000.

## 6. Demo data

`php artisan migrate --seed` creates (password `password` for every account):

| Account | Miners |
|---|---|
| `admin@example.com` (admin) | - |
| `alice@example.com` (customer 1) | Miner 1 (`172.28.0.50:9000`, always `online`) and miner 2 (`9001`, always `offline`) |
| `bob@example.com` (customer 2) | Miners 3 and 4 (`9002`, `9003`, random answers) |
| - | Miner 5 (`9004`), not assigned |

## 7. Everyday commands

| Task | Command |
|---|---|
| Start / stop | `docker compose up -d` / `docker compose down` |
| Status | `docker compose ps` |
| Shell in the PHP container | `docker compose exec app bash` |
| Artisan | `docker compose exec app php artisan <command>` |
| Run the tests | `docker compose exec app php artisan test` |
| Code style | `docker compose exec app ./vendor/bin/pint` |
| Run one polling round now | `docker compose exec app php artisan miners:poll` |
| Watch the polling jobs | `docker compose logs -f queue-polling` |
| Watch the code emails being sent | `docker compose logs -f queue` |
| Read the confirmation code emails | Open Mailpit at `http://localhost:8025` |
| Read the polling log (every poll, success and failure) | `docker compose exec app sh -c "tail -n 50 storage/logs/miners-*.log"` |
| MySQL shell | `docker compose exec mysql mysql -uminer -psecret miner_control` |
| Rebuild the database with demo data | `docker compose exec app php artisan migrate:fresh --seed` |
| Rebuild after a Dockerfile change | `docker compose build && docker compose up -d` |

## 8. Setup choices

| Choice | Reason |
|---|---|
| One Dockerfile and one compose file in the root | `docker compose up -d` from the project root starts everything |
| One PHP image for all PHP services | Same code and PHP version, different command per service |
| `php artisan serve` | Enough for development: the API makes no slow calls during a request |
| `queue:listen` | Reloads the code for every job, so changes apply straight away |
| `schedule:work` service | Does what the `* * * * * php artisan schedule:run` cron does on a server |
| MySQL settings as command flags | A `my.cnf` mounted from Windows is ignored by MySQL |
| MySQL on host port 3307 | Avoids a clash with a MySQL already installed on the machine |
| Separate `queue-polling` worker | Thousands of polls can't delay the code emails |

## 9. Troubleshooting

| Problem | Fix |
|---|---|
| `queue` or `scheduler` keep restarting on the first start | `vendor/` doesn't exist yet; run `composer install` (section 3) |
| `SQLSTATE[HY000] [2002] Connection refused` | `.env` must have `DB_HOST=mysql` and `DB_PORT=3306` |
| `Pool overlaps with other one on this address space` | Another Docker network uses `172.28.0.0/24`; change the subnet and the fake-device IP in `docker-compose.yml` and `FAKE_DEVICE_IP` in `.env` |
| Port 8000 or 3307 already in use | Set `APP_PORT` or `DB_FORWARD_PORT` in `.env`, for example `APP_PORT=8080`, then `docker compose up -d` |
| Every miner shows `unreachable` | Check that `fake-device` is running (`docker compose ps`) |
| Empty database wanted | `docker compose down -v` deletes the MySQL volume and all local data |
