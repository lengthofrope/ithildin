# Setup on the Fedora workstation

How to get Ithildin running from a clean checkout. Every command has a `make` target; `make help` lists them.

## 1. Prerequisites

- Docker Engine with the Compose plugin.
- **NVIDIA Container Toolkit**, so the `ollama` container gets the GPU:
  ```sh
  curl -s -L https://nvidia.github.io/libnvidia-container/stable/rpm/nvidia-container-toolkit.repo \
    | sudo tee /etc/yum.repos.d/nvidia-container-toolkit.repo
  sudo dnf install -y nvidia-container-toolkit
  sudo nvidia-ctk runtime configure --runtime=docker
  sudo systemctl restart docker
  ```
  Check: `docker info | grep -i runtimes` lists `nvidia`.
- **mkcert** (`sudo dnf install mkcert nss-tools`) for the LAN certificate.

## 2. `.env`

```sh
make init-env HOST=<lan-hostname> IP=<lan-ip>
```

This copies `.env.example` to `.env` with fresh secrets (`APP_KEY`, `DB_PASSWORD`, `NEO4J_PASSWORD`, `BACKUP_KEY`) and refuses to overwrite an existing `.env` unless `FORCE=1`. Fill in the values yourself if you prefer, but never put real values in `.env.example`: it is committed.

| Setting | Meaning |
|---------|---------|
| `APP_HOSTNAME` | The name the phone uses, for example `lpt-bdk.local` (Avahi announces `<hostname>.local` on the LAN) |
| `LAN_BIND_IP` | The workstation's LAN address; ports 80 and 443 are published on this address only |
| `HOST_UID`, `HOST_GID` | Your user and group id, so files written in the container stay yours |

Keep `BACKUP_KEY` somewhere outside the machine as well (password manager): backups cannot be restored without it.

## 3. Certificate

```sh
make certs
```

`bin/mkcert-lan.sh` installs the mkcert root CA on the workstation and writes `docker/certs/lan.pem` and `lan-key.pem` for `APP_HOSTNAME`, `LAN_BIND_IP` and `localhost`. The certificates are git-ignored.

### Trust the CA on the phone

The script prints the path of `rootCA.pem` (`mkcert -CAROOT`). Copy that file to the phone (never the key next to it).

- **iOS:** open the file, install the profile under Settings › General › VPN & Device Management, then turn on full trust under Settings › General › About › Certificate Trust Settings.
- **Android:** Settings › Security › Encryption & credentials › Install a certificate › CA certificate.

## 4. Start

```sh
make build
make up
make assets
make migrate
make ps
```

`make migrate` runs the PostgreSQL migrations and then `php artisan ithildin:graph-schema`, which creates the Neo4j uniqueness constraints, `realm_id` indexes and the `entity_names` fulltext index from the ontology; it is idempotent, so run `make migrate` again after changing `config/ontology.php`.

`make assets` runs `npm ci` and the Vite build inside the app container and writes `public/build`; `/`, `/offline` and `/sw.js` need it (without it `/` fails on the missing Vite manifest and `/sw.js` returns 404). Run it again after changing anything under `resources/`.

All of `app`, `queue`, `scheduler`, `postgres`, `redis`, `neo4j` and `ollama` should show `healthy`. `make gpu` should list the RTX A1000. Open `https://<APP_HOSTNAME>/up`: it answers 200 only while PostgreSQL, Redis and Neo4j answer. `https://<APP_HOSTNAME>/` renders the app shell. Plain HTTP redirects to HTTPS.

The Neo4j browser is at `http://127.0.0.1:7474` on the workstation only.

## 5. Tests

```sh
make test
make test-filter F="HealthTest"
```

The `test` profile runs Pest in the app image against database `ithildin_test` (own role, which cannot connect to the development database) and a separate `neo4j-test` container on tmpfs. The test containers sit on their own network and cannot resolve the development `neo4j` or `redis` hosts.

Parallel ANVIL lanes each get their own PostgreSQL database. `make test-lane-dbs` creates `ithildin_test_1` up to `_3` (`N=` for another count) and is safe to run again; `make test-lane SLOT=2 F="HealthTest"` runs filtered tests against `ithildin_test_2`. It starts the shared test dependencies with `--no-recreate` and runs with `--no-deps`, because a run from a lane worktree would otherwise recreate the development `postgres` container (its initdb bind path differs per checkout). `neo4j-test` and `redis-test` stay shared between lanes. The Backups tests wipe the shared `neo4j-test` container, so Neo4j-touching tests must not run in parallel lanes.

The test database role is created by `docker/postgres/initdb/` on the first start of an empty PostgreSQL volume. If the volume already existed before that script, recreate it (this deletes the development data): `make down`, `docker volume rm ithildin_postgres_data`, `make up`, `make migrate`.
