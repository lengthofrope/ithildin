.DEFAULT_GOAL := help

COMPOSE := docker compose
APP := $(COMPOSE) exec app
TEST := $(COMPOSE) --profile test run --rm test
TEST_DB ?= ithildin_test

.PHONY: help npm assets init-env certs build up down restart ps logs shell artisan migrate create-admin composer test test-filter test-lane test-lane-dbs test-down gpu backup restore

help: ## List the available targets
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

init-env: ## Create .env with fresh secrets (HOST=<hostname> IP=<lan-ip>, FORCE=1 to replace)
	@test -n "$(HOST)" -a -n "$(IP)" || { echo "Usage: make init-env HOST=<hostname> IP=<lan-ip> [FORCE=1]"; exit 1; }
	bin/init-env.sh $(HOST) $(IP) $(if $(FORCE),--force)

certs: ## Generate the mkcert LAN certificate from APP_HOSTNAME and LAN_BIND_IP
	bin/mkcert-lan.sh

build: ## Build the app image
	$(COMPOSE) build app

up: ## Start the stack in the background
	$(COMPOSE) up -d

down: ## Stop the stack, test containers included
	$(COMPOSE) --profile test down

restart: ## Restart the app, queue and scheduler
	$(COMPOSE) restart app queue scheduler

ps: ## Show service status and health
	$(COMPOSE) ps

logs: ## Follow the logs (S=<service> for one service)
	$(COMPOSE) logs -f $(S)

shell: ## Open a shell in the app container
	$(APP) bash

artisan: ## Run an artisan command (CMD="migrate:status")
	$(APP) php artisan $(CMD)

migrate: ## Run the database migrations
	$(APP) php artisan migrate --force

create-admin: ## Create a global admin (asks username and password; FORCE=1 when one exists)
	$(APP) php artisan ithildin:create-admin $(if $(FORCE),--force)

npm: ## Run an npm command in the app container (CMD="install")
	$(APP) npm $(CMD)

assets: ## Install frontend dependencies and build the Vite assets
	$(APP) sh -c "npm ci && npm run build"

composer: ## Run a Composer command in the app container (CMD="require foo/bar")
	$(APP) composer $(CMD)

test: ## Run the full Pest suite against the throwaway test databases
	$(TEST)

test-filter: ## Run tests matching a name or file (F="HealthTest")
	$(TEST) ./vendor/bin/pest --filter="$(F)"

test-lane: ## Run tests matching F in lane database ithildin_test_SLOT (SLOT=1 F="HealthTest")
	$(COMPOSE) --profile test up -d --no-recreate --wait postgres neo4j-test redis-test
	DB_TEST_DATABASE=$(TEST_DB)_$(SLOT) $(COMPOSE) --profile test run --rm --no-deps test ./vendor/bin/pest --filter="$(F)"

test-lane-dbs: ## Create the lane test databases ithildin_test_1 up to _N if missing (N=3)
	$(COMPOSE) exec -T postgres sh -s -- $(TEST_DB) $(or $(N),3) < docker/postgres/lanes/create-test-lane-databases.sh

test-down: ## Stop the test containers
	$(COMPOSE) --profile test stop neo4j-test redis-test

backup: ## Write an encrypted PostgreSQL and Neo4j backup to the backups volume
	$(APP) php artisan ithildin:backup

restore: ## Restore a backup into empty databases (TS=20261204-030000, FORCE=1 to replace existing data)
	@test -n "$(TS)" || { echo "Usage: make restore TS=<timestamp> [FORCE=1]"; exit 1; }
	$(APP) php artisan ithildin:restore $(TS) $(if $(FORCE),--force)

gpu: ## Check that Ollama sees the GPU
	$(COMPOSE) exec ollama nvidia-smi
