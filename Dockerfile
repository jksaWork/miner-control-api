# One PHP image for every PHP process in local development:
# the API server, the queue worker, the scheduler and the fake device.
# The project code is NOT copied in: docker-compose bind-mounts it, so edits apply instantly.
FROM php:8.3-cli-bookworm

# git + unzip: Composer needs them to download packages.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

# pdo_mysql : MySQL driver for Laravel.
# bcmath    : precise math helpers used by Laravel/packages.
# pcntl     : lets the queue worker kill a job that passes its $timeout.
# (pdo_sqlite is already built in: tests use SQLite in memory.)
RUN docker-php-ext-install pdo_mysql bcmath pcntl

# Development PHP settings.
RUN printf "date.timezone=UTC\nmemory_limit=512M\ndisplay_errors=On\nerror_reporting=E_ALL\n" \
    > /usr/local/etc/php/conf.d/zz-development.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Run as a normal user with the host's UID/GID, so files created inside the
# container (vendor/, logs, migrations) are owned by you on Linux/macOS.
ARG UID=1000
ARG GID=1000
RUN groupadd --non-unique --gid "${GID}" app \
    && useradd --non-unique --uid "${UID}" --gid app --create-home app

USER app
WORKDIR /var/www/html
