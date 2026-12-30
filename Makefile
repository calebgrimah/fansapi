# Local dev shortcuts. Everything runs in Docker; no PHP/Composer/Redis needed on the host.
# `make` or `make help` lists targets.

COMPOSE ?= docker compose
RUN     := $(COMPOSE) run --rm app
ARTISAN := $(RUN) php artisan
export UID := $(shell id -u)
export GID := $(shell id -g)

.DEFAULT_GOAL := help
.PHONY: help setup build install up down restart ps logs logs-horizon logs-app shell tinker \
        migrate fresh seed test test-red filter refresh schedule scheduler-on scheduler-off \
        workload-legacy workload-fixed workload psql redis-cli artisan clean zip urls

help: ## Show this help
	@awk 'BEGIN{FS=":.*##"} /^[a-zA-Z_-]+:.*##/ {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

## ---- first-time setup ---------------------------------------------------
setup: .env build install up key fresh ## One command from a clean checkout to a running stack
	@$(MAKE) urls

.env:
	cp .env.example .env

build: ## Build the PHP image
	$(COMPOSE) build

install: ## composer install (in the container)
	$(RUN) composer install

key: ## Generate APP_KEY if missing
	@grep -q '^APP_KEY=.\+' .env || $(ARTISAN) key:generate

## ---- stack lifecycle ----------------------------------------------------
up: ## Start web, horizon, scheduler, redis, postgres
	$(COMPOSE) up -d

down: ## Stop everything (keeps DB data)
	$(COMPOSE) down

restart: ## Restart horizon + web (picks up config/code changes in workers)
	$(COMPOSE) restart horizon web

ps: ## Show service status
	$(COMPOSE) ps

urls: ## Print local URLs
	@echo "UI       http://localhost:8000"
	@echo "Horizon  http://localhost:8000/horizon"

logs: ## Tail all service logs
	$(COMPOSE) logs -f --tail=100

logs-horizon: ## Tail worker logs only
	$(COMPOSE) logs -f --tail=100 horizon

logs-app: ## Tail the structured JSON log file (storage/logs/fansapi.jsonl)
	tail -f storage/logs/fansapi.jsonl

## ---- database -----------------------------------------------------------
migrate: ## Run migrations
	$(ARTISAN) migrate --force

fresh: ## Drop everything, migrate, seed the incident profile (madison420ivy)
	$(ARTISAN) migrate:fresh --seed --force

seed: ## Seed only
	$(ARTISAN) db:seed --force

psql: ## psql shell into the dev database
	$(COMPOSE) exec postgres psql -U fansapi fansapi

redis-cli: ## redis-cli shell
	$(COMPOSE) exec redis redis-cli

## ---- tests --------------------------------------------------------------
test: ## Run the full test suite (uses the fansapi_test database)
	$(ARTISAN) test

filter: ## Run tests matching a name: make filter f=older_revision
	$(ARTISAN) test --filter=$(f)

test-red: ## Run only the legacy-handler reproduction tests
	$(ARTISAN) test tests/Feature/IncidentReproductionTest.php

## ---- running the app ----------------------------------------------------
refresh: ## Refresh one profile now (in-process): make refresh u=madison420ivy
	$(ARTISAN) profiles:refresh $(or $(u),madison420ivy) --sync

schedule: ## Enqueue due profiles once (what the scheduler does each minute)
	$(ARTISAN) profiles:schedule

scheduler-on: ## Start the per-minute scheduler container
	$(COMPOSE) start scheduler

scheduler-off: ## Stop the scheduler (needed while workload runs)
	$(COMPOSE) stop scheduler

workload-legacy: scheduler-off ## 60s two-account workload on the BROKEN handler ("before")
	$(ARTISAN) workload:run --mode=legacy --duration=60

workload-fixed: scheduler-off ## 60s two-account workload on the fixed code ("after")
	$(ARTISAN) workload:run --mode=fixed --duration=60

workload: workload-legacy workload-fixed ## Run before, then after
	@echo "results: storage/workload/{legacy,fixed}.json"

## ---- misc ---------------------------------------------------------------
shell: ## Shell in the app container
	$(RUN) sh

tinker: ## Laravel tinker
	$(ARTISAN) tinker

artisan: ## Any artisan command: make artisan c="route:list"
	$(ARTISAN) $(c)

clean: ## Remove containers AND volumes (wipes the dev database)
	$(COMPOSE) down -v

zip: ## Build Caleb_Grimah.zip without vendor/.env/logs/caches
	@rm -f Caleb_Grimah.zip
	zip -qr Caleb_Grimah.zip . -x 'vendor/*' '.git/*' '.env' '.env.backup' '.env.production' '.env.*.local' 'node_modules/*' 'storage/logs/*.log' 'storage/logs/*.jsonl' 'storage/workload/*' 'storage/framework/views/*.php' 'storage/framework/cache/data/*' 'storage/framework/sessions/*' 'bootstrap/cache/*.php' 'public/vendor/*' '.phpunit.result.cache' '*.zip'
	@echo "wrote Caleb_Grimah.zip"
