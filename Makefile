.DEFAULT_GOAL := help

COMPOSE := docker compose
APP := $(COMPOSE) exec app
TEST := $(COMPOSE) --profile test run --rm test

.PHONY: help init-env certs build up down restart ps logs shell artisan migrate create-admin composer test test-filter test-down gpu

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

down: ## Stop the stack
	$(COMPOSE) down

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

composer: ## Run a Composer command in the app container (CMD="require foo/bar")
	$(APP) composer $(CMD)

test: ## Run the full Pest suite against the throwaway test databases
	$(TEST)

test-filter: ## Run tests matching a name or file (F="HealthTest")
	$(TEST) ./vendor/bin/pest --filter="$(F)"

test-down: ## Stop the test containers
	$(COMPOSE) --profile test stop neo4j-test redis-test

gpu: ## Check that Ollama sees the GPU
	$(COMPOSE) exec ollama nvidia-smi
