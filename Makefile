# Local dev shortcuts. Everything runs in Docker; no PHP/Composer/Redis needed on the host.
# Run `make` or `make help` to list every command with a short description.

COMPOSE ?= docker compose
RUN     := $(COMPOSE) run --rm app
ARTISAN := $(RUN) php artisan
export UID := $(shell id -u)
export GID := $(shell id -g)

.DEFAULT_GOAL := help
.PHONY: help setup build install up down restart ps urls logs logs-horizon logs-app \
        migrate fresh seed db-profiles psql redis-cli \
        test test-red test-live test-concurrency test-replay filter verify \
        demo refresh refresh-async schedule scheduler-on scheduler-off horizon-status \
        workload-legacy workload-fixed workload shell tinker artisan clean zip

help: ## Show all available commands with descriptions
	@awk 'BEGIN{FS=":.*##"} /^[a-zA-Z0-9_-]+:.*##/ {printf "  \033[36m%-18s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

## ---- first-time setup ---------------------------------------------------
setup: .env build install key up fresh ## One-command setup from clean checkout to running stack
	@$(MAKE) urls

.env:
	cp .env.example .env

build: ## Build the PHP 8.4 Docker image
	$(COMPOSE) build

install: ## Install Composer dependencies inside the container
	$(RUN) composer install

key: ## Generate APP_KEY in .env if missing
	@grep -q '^APP_KEY=.\+' .env || $(ARTISAN) key:generate

## ---- stack lifecycle ----------------------------------------------------
up: ## Start web, horizon, scheduler, redis, and postgres
	$(COMPOSE) up -d

down: ## Stop all containers (keeps database data)
	$(COMPOSE) down

restart: ## Restart horizon + web to pick up code/config changes
	$(COMPOSE) restart horizon web

ps: ## Show status of all Docker services
	$(COMPOSE) ps

horizon-status: ## Check whether Horizon queue workers are running
	$(ARTISAN) horizon:status

urls: ## Print local web UI and Horizon dashboard URLs
	@echo "UI       http://localhost:$${APP_PORT:-8000}"
	@echo "Horizon  http://localhost:$${APP_PORT:-8000}/horizon"

logs: ## Tail logs from all Docker services
	$(COMPOSE) logs -f --tail=100

logs-horizon: ## Tail Horizon worker logs only
	$(COMPOSE) logs -f --tail=100 horizon

logs-app: ## Tail structured JSON application logs (storage/logs/fansapi.jsonl)
	@mkdir -p storage/logs && touch storage/logs/fansapi.jsonl
	tail -f storage/logs/fansapi.jsonl

## ---- database & inspection ----------------------------------------------
migrate: ## Run pending database migrations
	$(ARTISAN) migrate --force

fresh: ## Reset DB, run migrations, and seed madison420ivy (likes 120k, rev 10)
	$(ARTISAN) migrate:fresh --seed --force

seed: ## Seed madison420ivy without dropping tables
	$(ARTISAN) db:seed --force

db-profiles: ## Print current profiles table snapshot (likes, rev, status, failures)
	$(COMPOSE) exec -T postgres psql -U fansapi fansapi -c "SELECT username, likes, posts_count, revision, last_attempt_status, last_success_at, last_failure_reason FROM profiles ORDER BY id LIMIT 50;"

psql: ## Open an interactive psql shell to the dev database
	$(COMPOSE) exec postgres psql -U fansapi fansapi

redis-cli: ## Open an interactive redis-cli shell
	$(COMPOSE) exec redis redis-cli

## ---- tests & verification -----------------------------------------------
test: ## Run the full 82-test PHPUnit suite (uses fansapi_test DB)
	$(ARTISAN) test

test-red: ## Run the legacy-handler incident reproduction tests
	$(ARTISAN) test tests/Feature/IncidentReproductionTest.php

test-live: ## Run live-adapter tests (favoritedCount, fencing, challenges, breaker)
	$(ARTISAN) test tests/Feature/LiveAdapterTest.php

test-concurrency: ## Run 8-process forked Postgres concurrency tests
	$(ARTISAN) test tests/Feature/ConcurrencyTest.php

test-replay: ## Run real Redis redelivery & permanent-failure tests
	$(ARTISAN) test tests/Feature/RedisReplayTest.php

filter: ## Run tests matching a filter: make filter f=older_revision
	@test -n "$(f)" || (echo "Usage: make filter f=<pattern>" && exit 1)
	$(ARTISAN) test --filter=$(f)

verify: test ## Run full test suite and verify zero upstream token leaks in logs
	@if [ -f storage/logs/fansapi.jsonl ] && [ -f .env ]; then \
	  TOKEN=$$(grep '^UPSTREAM_TOKEN=' .env | cut -d= -f2-); \
	  if [ -n "$$TOKEN" ] && grep -Fq "$$TOKEN" storage/logs/fansapi.jsonl; then \
	    echo "ERROR: UPSTREAM_TOKEN found in storage/logs/fansapi.jsonl"; exit 1; \
	  fi; \
	fi
	@echo "OK: full test suite passed and zero token leaks in logs"

## ---- running the app & workloads ----------------------------------------
demo: up fresh refresh db-profiles urls ## One-command demo: seed madison420ivy, refresh it, show DB & URLs

refresh: ## Refresh one profile synchronously: make refresh u=madison420ivy
	$(ARTISAN) profiles:refresh $(or $(u),madison420ivy) --sync

refresh-async: ## Queue one profile refresh on Horizon: make refresh-async u=madison420ivy
	$(ARTISAN) profiles:refresh $(or $(u),madison420ivy)

schedule: ## Run one scheduler tick to enqueue all due profiles
	$(ARTISAN) profiles:schedule

scheduler-on: ## Start the per-minute scheduler container
	$(COMPOSE) start scheduler

scheduler-off: ## Stop the scheduler container (used during workload runs)
	$(COMPOSE) stop scheduler

workload-legacy: scheduler-off ## Run 60s two-account workload on BROKEN legacy handler ("before")
	$(ARTISAN) workload:run --mode=legacy --duration=60

workload-fixed: scheduler-off ## Run 60s two-account workload on FIXED handler ("after")
	$(ARTISAN) workload:run --mode=fixed --duration=60

workload: workload-legacy workload-fixed ## Run both before (legacy) and after (fixed) 60s workloads
	@echo "results: storage/workload/{legacy,fixed}.json"

## ---- misc & packaging ---------------------------------------------------
shell: ## Open a shell inside the PHP container
	$(RUN) sh

tinker: ## Open Laravel Tinker REPL
	$(ARTISAN) tinker

artisan: ## Run any artisan command: make artisan c="route:list"
	@test -n "$(c)" || (echo 'Usage: make artisan c="route:list"' && exit 1)
	$(ARTISAN) $(c)

clean: ## Stop containers and delete Docker volumes (wipes dev DB)
	$(COMPOSE) down -v

zip: ## Build clean submission archive Caleb_Grimah.zip
	@rm -f Caleb_Grimah.zip
	@if [ -d .git ]; then \
	  git archive --format=zip --prefix=Caleb_Grimah/ -o Caleb_Grimah.zip HEAD; \
	else \
	  zip -qr Caleb_Grimah.zip . -x 'vendor/*' '.git/*' '.env' '.env.backup' '.env.production' '.env.*.local' 'node_modules/*' 'storage/logs/*.log' 'storage/logs/*.jsonl' 'storage/workload/*' 'storage/framework/views/*.php' 'storage/framework/cache/data/*' 'storage/framework/sessions/*' 'bootstrap/cache/*.php' 'public/vendor/*' '.phpunit.result.cache' '*.zip'; \
	fi
	@echo "wrote Caleb_Grimah.zip"
