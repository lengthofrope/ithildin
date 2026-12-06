FROM dunglas/frankenphp:php8.5-bookworm

ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg unzip git poppler-utils \
    && install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt bookworm-pgdg main" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client-17 \
    && apt-get clean

RUN install-php-extensions pdo_pgsql redis sodium pcntl intl zip bcmath gd opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node:22-bookworm-slim /usr/local/ /usr/local/node/
ENV PATH="/usr/local/node/bin:${PATH}"

RUN groupadd --gid ${GID} ithildin \
    && useradd --uid ${UID} --gid ${GID} --create-home ithildin \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R ${UID}:${GID} /config/caddy /data/caddy \
    && install -d -o ${UID} -g ${GID} /backups

COPY docker/app/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app
USER ithildin
