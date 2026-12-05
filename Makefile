.DEFAULT_GOAL := help

COMPOSE := docker compose
APP := $(COMPOSE) exec app
TEST := $(COMPOSE) --profile test run --rm test
TEST_DB ?= ithildin_test

PASSTHROUGH := artisan composer npm

.PHONY: $(PASSTHROUGH)

ifneq ($(filter $(firstword $(MAKECMDGOALS)),$(PASSTHROUGH)),)
CMD := $(wordlist 2,$(words $(MAKECMDGOALS)),$(MAKECMDGOALS))

%:
	@:
endif

artisan: ## Run an artisan command (make artisan migrate:status, or CMD="...")
	$(APP) php artisan $(CMD)

npm: ## Run an npm command in the app container (make npm install, or CMD="...")
	$(APP) npm $(CMD)

composer: ## Run a Composer command in the app container (make composer require foo/bar, or CMD="...")
	$(APP) composer $(CMD)

ifeq ($(filter $(firstword $(MAKECMDGOALS)),$(PASSTHROUGH)),)

.PHONY: help assets init-env certs build up down restart rebuild ps logs shell migrate create-admin test test-js test-filter test-lane test-lane-dbs test-down gpu backup restore models eval rebuild-notes rebuild-graph reembed reextract embed-entities duplicate-check enrich discover

help: ## List the available targets
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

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

restart: ## Restart the app, the queue workers and the scheduler
	$(COMPOSE) restart app queue queue-extraction scheduler

rebuild: ## Stop the stack if it runs, rebuild the image, start it healthy and run the migrations
	@if [ -n "$$($(COMPOSE) ps -q)" ]; then $(MAKE) --no-print-directory down; fi
	$(MAKE) --no-print-directory build
	$(COMPOSE) up -d --wait
	$(MAKE) --no-print-directory migrate

ps: ## Show service status and health (app, queue, queue-extraction, scheduler, databases)
	$(COMPOSE) ps

logs: ## Follow the logs (S=<service> for one service)
	$(COMPOSE) logs -f $(S)

shell: ## Open a shell in the app container
	$(APP) bash

migrate: ## Run the database migrations, then apply the Neo4j graph schema
	$(APP) php artisan migrate --force
	$(APP) php artisan ithildin:graph-schema

create-admin: ## Create a global admin (asks username and password; FORCE=1 when one exists)
	$(APP) php artisan ithildin:create-admin $(if $(FORCE),--force)

assets: ## Install frontend dependencies and build the Vite assets
	$(APP) sh -c "npm ci && npm run build"

test: ## Run the full Pest suite against the throwaway test databases
	$(TEST)

test-js: ## Run the TypeScript unit tests (Vitest)
	$(TEST) npm run test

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

models: ## Pull every model of the enabled Ollama providers into the ollama container
	@names="$$($(COMPOSE) exec -T app php artisan ithildin:ollama-models)" || exit 1; \
	test -n "$$names" || { echo "No enabled Ollama provider offers a model."; exit 1; }; \
	for name in $$names; do $(COMPOSE) exec -T ollama ollama pull "$$name" || exit 1; done

eval: ## Run the eval set through the agent in the realm "Eval" (BASELINE=1 marks the run as baseline, RAG=1 asks through plain RAG)
	$(APP) php artisan ithildin:eval $(if $(BASELINE),--baseline) $(if $(RAG),--rag)

rebuild-notes: ## Re-embed every note and rewrite the note graph (REALM=<id> for one realm)
	$(APP) php artisan ithildin:rebuild-notes $(if $(REALM),--realm=$(REALM))

rebuild-graph: ## Rebuild the ontology graph from note facts and import rows (REALM=<id> for one realm)
	$(APP) php artisan ithildin:rebuild-graph $(REALM)

reextract: ## Queue a new extraction for every capture and import note of a realm (REALM=<id>)
	@test -n "$(REALM)" || { echo "Usage: make reextract REALM=<realm id>"; exit 1; }
	$(APP) php artisan ithildin:reextract $(REALM)

enrich: ## Queue the enrichment of every work and artist with an external id in a realm (REALM=<id>; RETRY=1 also re-queues failed and skipped ones)
	@test -n "$(REALM)" || { echo "Usage: make enrich REALM=<realm id> [RETRY=1]"; exit 1; }
	$(APP) php artisan ithildin:enrich $(REALM) $(if $(RETRY),--retry)

embed-entities: ## Embed the names and aliases of entity nodes for candidate lookup (REALM=<id> for one realm)
	$(APP) php artisan ithildin:embed-entities $(REALM)

duplicate-check: ## Store merge candidates for duplicate-looking nodes (REALM=<id> for one realm; also runs daily at 03:30)
	$(APP) php artisan ithildin:duplicate-check $(REALM)

discover: ## Recompute discovery suggestions and interest clusters (REALM=<id> for one realm; also runs daily at 04:00)
	$(APP) php artisan ithildin:discover $(if $(REALM),--realm=$(REALM))

reembed: ## Re-embed the notes of the realms on an embeddings model (MODEL=<name or id>)
	@test -n "$(MODEL)" || { echo "Usage: make reembed MODEL=<provider model name or id>"; exit 1; }
	$(APP) php artisan ithildin:reembed "$(MODEL)"

endif
