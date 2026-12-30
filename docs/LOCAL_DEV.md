# Local development flow

Everything runs in Docker. The host needs only **Docker + Compose + make**. No PHP, Composer, Redis or Postgres install.
`make help` lists every shortcut; this page explains when to use which.

## 1. First time

```bash
make setup      # .env, build image, composer install, start stack, APP_KEY, migrate + seed
```
Then open http://localhost:8000 (profiles table, Scout search via `?q=`) and http://localhost:8000/horizon.
`make setup` is idempotent; rerun it if something half-failed.

## 2. What is running

| service | what it does |
|---|---|
| `web` | `artisan serve` (8 PHP workers). Serves the UI **and the fake OnlyFans upstream** at `/fake-upstream/...` |
| `horizon` | 4 queue workers (fixed pool). Config: `config/horizon.php` |
| `scheduler` | runs `profiles:schedule` every minute, which enqueues due profiles |
| `postgres` | databases `fansapi` (dev) and `fansapi_test` (tests; created by `docker/postgres-init.sql`) |
| `redis` | queue, cache, locks, account cooldowns, and fake-upstream scenario state |
| `app` | one-off container behind every `make` command that runs PHP |

The source tree is bind-mounted, so **code edits show up immediately in `web` and in any `make` command**. **Horizon workers are long-lived and keep old code in memory**; run `make restart` after changing jobs, services or config.

## 3. Daily loop

```bash
make up                    # start the stack
# edit code
make test                  # full suite (~10s), uses fansapi_test, never touches dev data
make filter f=older_revision   # one test by name (regex on the method name)
make restart               # reload workers after editing jobs/services/config
make refresh u=madison420ivy   # run one refresh in-process and print the result
make logs-horizon          # watch the workers
make logs-app              # structured JSON log (storage/logs/fansapi.jsonl)
make down                  # stop (data kept); `make clean` also wipes the DB
```

Handy inspection:
```bash
make psql        # select username, likes, revision, last_attempt_status, last_success_at, last_failure_reason from profiles;
make redis-cli   # KEYS fansapi:*  (cooldowns, concurrency slots), HGETALL fake:stats
make tinker
make artisan c="route:list"
```
Follow one job through the logs:
```bash
jq -c 'select(.context.profile_id==5) | {t:.datetime,e:.context.event,o:.context.outcome,s:.context.http_status,a:.context.attempt}' storage/logs/fansapi.jsonl
```

## 4. Driving the fake upstream by hand

State lives in Redis, so you can change upstream behaviour while workers run (`make redis-cli`):

```
# make account 1 return 429 (no Retry-After) for the next 30s. Modes: ok | 429 | 500 | flaky | malformed | 404
HSET fake:account:1 mode 429 until <unix-seconds-30s-from-now>   # use: redis-cli TIME for "now"

# switch a profile to the new response shape (profile.likes)
HSET fake:profile:madison420ivy format new
# change what the upstream says
HSET fake:profile:madison420ivy likes 100000
```
Then `make refresh` and check the profile with `make psql`. Each OK response bumps the upstream `revision`.
Reset with `make fresh` (re-seeds `madison420ivy` at likes 120000 / rev 10 and resets the fake).

## 5. Reproducing the incident

```bash
make test-red       # the legacy handler's bugs, pinned as passing tests (docs/evidence/red-run.txt)
make workload       # before (legacy) then after (fixed); writes storage/workload/{legacy,fixed}.json
```
`workload-*` stops the `scheduler` container itself (the workload schedules once per second and wipes the profiles, accounts and fake-upstream state). **Afterwards run `make fresh` to get `madison420ivy` back, then `make scheduler-on`** to resume normal scheduling.
Toggle mode on live workers without a restart: `make redis-cli` → `SET fansapi:mode legacy` (or `DEL fansapi:mode` to go back to `FANSAPI_MODE`).

## 6. Where things live

```
app/Upstream/    ProfileClient (HTTP), ProfileResponseParser (validation)
app/Services/    ProfileRefresher (classify), ProfileStore (the only writer), RefreshScheduler, AccountCooldown
app/Jobs/        RefreshProfile + Middleware/AccountGate (per-account isolation)
app/Legacy/      the broken handler, kept only for the before/after runs
tests/fixtures/responses/   upstream response fixtures
docs/evidence/   red/green test output, workload results, log trace
config/fansapi.php          all tunables (thresholds, cooldown, retry limits)
```
Timeout invariants (HTTP 10s < job 30s < worker 35s < `retry_after` 90s) are asserted in `QueueBehaviourTest`. If you change one, run `make test`.

## 7. Troubleshooting

* **`permission denied` writing `storage/` or `vendor/`**: containers run as your UID/GID (the Makefile exports them). If you ran `docker compose` directly with a different user, `sudo chown -R $USER .`.
* **Port 8000 in use**: change the `ports` mapping in `docker-compose.yml`.
* **Jobs not being picked up**: `make ps` (is `horizon` up?), `make logs-horizon`; Horizon needs a `make restart` after code changes.
* **Tests fail with a Postgres/Redis connection error**: `make up` first; tests use the `postgres` and `redis` containers (Redis db 5, flushed on every test).
* **Profile `madison420ivy` missing** (after a workload): `make fresh`.
* **SELinux hosts (Fedora)**: volumes are mounted with `:z` already.
* **Reset everything**: `make clean && make setup`.

## 8. Packaging the submission
`make zip` → `../Firstname_Lastname.zip` (no `vendor/`, `.env`, logs). Rename before sending.
