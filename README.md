# FansAPI profile-refresh service (Laravel 13, Redis, Horizon, Postgres)

Fetches a creator profile (`madison420ivy`), keeps the **last valid** data safe when the upstream misbehaves, and keeps a multi-account queue moving when one account is rate-limited.

> **Not verified against the real onlyfans.com.** There is no public/official OnlyFans API — the live endpoint is behind Cloudflare and dynamic request signing. This submission uses local data (`FakeUpstreamController` + fixtures) so the incident and queue recovery are 100% repeatable. See [Live OnlyFans.com retrieval](#live-onlyfanscom-retrieval-implemented-adapter--remaining-live-env-dependencies) for the implemented live adapter, global circuit breaker, and remaining live-environment dependencies.

## Run it

Everything runs in Docker via one-command `Makefile` shortcuts (`make help`). Full local workflow: [docs/LOCAL_DEV.md](docs/LOCAL_DEV.md).

```bash
# Fastest start (one command: .env, build, composer install, start stack, key, migrate + seed)
make setup

# Run the full verification suite (82 tests + log secret-leak check)
make verify

# One-command demo (seed madison420ivy, run refresh, print DB snapshot & URLs)
make demo

# Run the repeatable 60s before/after workloads
make workload
```

UI: http://localhost:8000 (profiles, Scout search `?q=`), Horizon: http://localhost:8000/horizon. Logs: JSON lines on stderr and `storage/logs/fansapi.jsonl`.
`docker compose up` also starts a `scheduler` container that runs `profiles:schedule` every minute (`make workload-*` stops it automatically before running).

### Makefile quick reference

| Command | What it does |
|---|---|
| `make setup` | Clean checkout → running stack (`.env`, Docker build, `composer install`, containers up, `APP_KEY`, `migrate:fresh --seed`) |
| `make demo` | Seeds `madison420ivy`, runs a synchronous refresh, prints the `profiles` table snapshot and local URLs |
| `make verify` | Runs the full 82-test PHPUnit suite and verifies zero `UPSTREAM_TOKEN` leaks in `storage/logs/fansapi.jsonl` |
| `make test` | Runs all 82 unit/feature tests against `fansapi_test` |
| `make test-red` | Runs `IncidentReproductionTest` (pins all 5 legacy-handler bugs) |
| `make test-live` | Runs `LiveAdapterTest` (`favoritedCount`, `last_fetched_at` fencing, HTML challenges, `UpstreamCircuitBreaker`, custom signer) |
| `make test-concurrency` | Runs 8 forked OS processes against Postgres (`ConcurrencyTest`) |
| `make test-replay` | Runs real Redis reservation redelivery & end-to-end permanent `404` failure (`RedisReplayTest`) |
| `make filter f=<name>` | Runs tests matching `<name>` (e.g. `make filter f=older_revision`) |
| `make refresh u=<user>` | Refreshes one profile synchronously and prints its JSON state (defaults to `madison420ivy`) |
| `make refresh-async u=<user>` | Claims `refresh_queued_at` and queues a refresh job on Horizon |
| `make schedule` | Runs one `profiles:schedule` tick to enqueue due profiles |
| `make workload` | Runs `workload-legacy` ("before") then `workload-fixed` ("after") for 60s each |
| `make db-profiles` | Prints a quick Postgres snapshot of `profiles` (likes, posts, revision, status, failure reason) |
| `make horizon-status` | Checks Horizon worker pool health |
| `make restart` | Restarts `horizon` and `web` to pick up code or `.env` changes |
| `make logs-app` / `make logs-horizon` | Tails structured JSON logs (`fansapi.jsonl`) or Horizon worker output |
| `make zip` | Builds a clean `Caleb_Grimah.zip` directly from git `HEAD` (no `vendor/`, `.env`, or logs) |

### Environment variables (`.env.example`)

Copy `.env.example` to `.env` (done automatically by `make setup`). To test against a live upstream or internal gateway, set `UPSTREAM_DRIVER=live` and supply your values below, then run `make restart`:

| Variable | Default | What it does |
|---|---|---|
| `FANSAPI_MODE` | `fixed` | `fixed` runs the protected pipeline; `legacy` replays the broken pre-incident handler |
| `UPSTREAM_DRIVER` | `fake` | `fake` uses the local incident fake (strict `revision` required); `live` enables revisionless `last_fetched_at` fencing + native `favoritedCount` mapping |
| `UPSTREAM_BASE_URL` | `http://web:8000/fake-upstream` | Base URL of the upstream API or internal signing/proxy gateway |
| `UPSTREAM_PATH_TEMPLATE` | `/api2/v2/users/{username}` | Endpoint path template (`{username}` is URL-encoded per profile) |
| `UPSTREAM_TOKEN` | `local-dev-secret-token` | Bearer token sent in `Authorization` header (redacted from all logs) |
| `UPSTREAM_PROXY` | *(empty)* | Optional HTTP/SOCKS egress proxy URL (e.g. `http://user:pass@proxy:8080`) |
| `UPSTREAM_REQUIRE_REVISION` | *(auto)* | Optional override (`true`/`false`); defaults to `true` for `fake`, `false` for `live` |
| `UPSTREAM_USER_AGENT` | *(empty)* | Optional `User-Agent` header for live upstream requests |
| `UPSTREAM_APP_TOKEN` | *(empty)* | Optional OnlyFans-compatible `app-token` header (redacted from logs) |
| `UPSTREAM_X_BC` | *(empty)* | Optional OnlyFans-compatible `x-bc` browser ID header (redacted from logs) |
| `UPSTREAM_COOKIE` | *(empty)* | Optional session `Cookie` header for authenticated calls (redacted from logs) |
| `FANSAPI_FAKE_UPSTREAM` | *(auto)* | Forces `/fake-upstream/...` route on/off; enabled automatically in `local`/`testing` only |
| `REDIS_QUEUE_RETRY_AFTER` | `90` | Redis reservation timeout in seconds (must stay `> worker timeout 35s > job timeout 30s`) |
| `SCOUT_DRIVER` | `database` | Laravel Scout driver for `/?q=` search (`database` locally; swap to Meilisearch/Typesense at scale) |

## 1. The incident and how it was reproduced

Handler as it was in production (`app/Legacy/LegacyProfileHandler.php`, a reconstruction):
```php
$likes = $json['likes'] ?? 0;      // then: last_attempt_status='success', last_success_at=now()
```
`IncidentReproductionTest` pins what it does (all five pass **against the legacy handler**; profile starts at likes 120,000 / rev 10):

| upstream returns | stored likes | status | what is wrong |
|---|---|---|---|
| old format, rev 11, likes 121000 | 121000 | success | correct, so nothing looked wrong before the change |
| **new format** `{revision:11, profile:{likes:121000}}` | **0** | "success" | `likes` not at top level, defaulted to 0; revision ignored |
| HTTP 429 | **0** | "success" | error body has no likes, same default |
| HTTP 500, empty body | **0** | "success" | same |
| older revision (10) arriving after 11 | 120000 (regressed from 121000) | success | no ordering check |

That explains the symptoms: **"completed" jobs with stale/empty data** (the job never failed), and the stale reschedule: a profile that was zeroed is rescheduled 72h away because 0 < 100k, with `last_success_at` lying. **"Oldest waiting job keeps getting older / one busy account delays others"**: the legacy path sleeps inside the worker on 429 and has no per-account limit, so a rate-limited account holds all 4 workers.

Red/green: `docs/evidence/red-run.txt` = new tests against the legacy handler (**20 failed, 6 passed**). `docs/evidence/green-run.txt` = after the fix (**82 passed, 350 assertions**).

## 2. The fix (data protection)

* `ProfileClient` (`UpstreamDriver`) + `RequestSigner`: memory-bounded HTTP adapter that works identically for `UPSTREAM_DRIVER=fake` and `UPSTREAM_DRIVER=live`. Streams responses with a 1 MiB body-size cap (`max_response_bytes`), requests `Accept-Encoding: gzip, deflate`, supports configurable `UPSTREAM_PATH_TEMPLATE`, optional `UPSTREAM_PROXY`, and swappable `RequestSigner` header injection (`UPSTREAM_TOKEN`, `UPSTREAM_APP_TOKEN`, `UPSTREAM_X_BC`, `UPSTREAM_COOKIE`, `UPSTREAM_USER_AGENT`), parses `Retry-After` headers, and detects HTML/Cloudflare challenge pages.
* `ProfileResponseParser`: accepts top-level `likes` or `profile.likes` (plus OnlyFans's native `favoritedCount`) and extracts full profile metadata (`name`, `about`, `avatar`, `header`, `postsCount`, `photosCount`, `videosCount`, `subscribePrice`, `isVerified`, `location`, `website`). `likes` must be present, an int (or digit string) and ≥ 0. Explicit `0` is valid. Missing, null, negative, float, text or bool are invalid. In default/strict mode (`fake`), `revision` must be an int ≥ 1; in `live` mode, if upstream omits `revision`, `ProfileStore` fences out-of-order writes using a monotonic `last_fetched_at` timestamp. If a `profile` object exists, likes is read only from it (no silent fallback).
* `ProfileRefresher` classifies every attempt: transport/timeout/oversized/5xx/408/HTML challenge → *transient*; 429 → *rate_limited*; 2xx that fails validation → *invalid*; multi-account `401`/`403` spike (≥ 3 distinct accounts in 60s) → trips `UpstreamCircuitBreaker` and classifies as *transient* so global signing/gateway drift doesn't lock healthy profiles out for 6h; isolated 4xx (e.g. `404`) → *permanent*.
* `ProfileStore` is the **only writer**. One transaction: `SELECT … FOR UPDATE` on the profile row, compare revision (or `last_fetched_at` fence when `revision` is omitted in live mode), write profile + `refresh_attempts` row (with actual HTTP status) + clear `refresh_queued_at` atomically. Newer revision → `success`; same → `unchanged` (data confirmed current, schedule advances); older → `stale` (discarded). Failures write only the attempt/failure columns, never `likes`, `revision` or `last_success_at`.
* Three separate stories on `profiles`: `last_attempt_at/status`, `last_success_at`, `last_failure_at/reason/consecutive_failures`. `refresh_attempts` keeps the per-attempt audit trail (job uuid, attempt no, http status, revision, duration).
* Duplicates: `UNIQUE(username)` plus `Profile::ensure()` (`INSERT … ON CONFLICT DO NOTHING`); the row lock plus revision/timestamp guard makes concurrent/duplicate jobs idempotent.
* Scheduling: `likes > 100000` → 24h, otherwise 72h (exactly 100,000 → 72h). `RefreshScheduler` claims due rows with one `UPDATE … WHERE id IN (SELECT … FOR UPDATE SKIP LOCKED) RETURNING`, backed by a partial index (`WHERE refresh_queued_at IS NULL`), setting `refresh_queued_at`, so a pending profile is never queued again. If Redis dispatch fails mid-batch, all remaining undispatched claims are released immediately. A claim older than 45 min is treated as lost and retaken.
* Security: `/fake-upstream/...` is gated to `local`/`testing` (or `FANSAPI_FAKE_UPSTREAM=true`). `RedactSecrets` strips configured tokens/cookies/headers from messages, nested arrays, and `Throwable` objects in context across all log channels.

Tests that cover the brief: format & full metadata (`ProfileResponseParserTest`, `DataProtectionTest`), failed/oversized requests (`DataProtectionTest`), live adapter / `favoritedCount` / `last_fetched_at` fencing / HTML challenges / global circuit breaker / custom signer (`LiveAdapterTest`), duplicate execution (`ConcurrencyTest` forks 8 real processes, one Postgres connection each, racing creation and revisions 11/12/10/12/11/9/12/11 → one row, revision 12, one `success` at rev 12), older response last (`DataProtectionTest`, `ConcurrencyTest`, `LiveAdapterTest`), replay & end-to-end permanent failure (`RedisReplayTest`), cadence/pending/partial-batch recovery (`SchedulingTest`), Scout search (`ProfilesControllerTest`), secret & exception redaction (`RedactSecretsTest`).

## 3. Keeping the queue moving

| upstream result | treatment | retry limit |
|---|---|---|
| 429 (with or without Retry-After) | start **account** cooldown: honours `Retry-After` if present (clamped to 300s), else 3–8s random; job `release()`d with jitter; no worker held, no HTTP call while cooling | bounded by `retryUntil` 30 min, not by attempt count |
| timeout / connection / 5xx / empty-body 500 | released with jittered exponential backoff (3–5s, 6–10s, 12–20s) | 4 failures, then `failed()` |
| 200 but invalid body | same backoff | 2 failures (could be a bad deploy upstream, not worth hammering) |
| 401/403/404/410/other 4xx | `fail()` immediately, next refresh pushed 6h | none |

Middleware order: `WithoutOverlapping("profile-{id}")` runs **first** so duplicate jobs for the same profile are dropped immediately without consuming an account funnel slot. `AccountGate` runs second: a Redis funnel allows at most **3 concurrent jobs per account** with 4 workers, so a failing account cannot take every worker. Jobs over the cap or in cooldown are released 1–2s / `remaining+jitter`, not slept on. Why per-account caps and not just a Redis queue per account: the number of accounts is unbounded, and funnel keys cost nothing when idle.

### Timeouts (how the numbers relate)
`HTTP timeout 10s < job timeout 30s < worker (Horizon supervisor) timeout 35s < Redis retry_after 90s`, and the overlap-lock TTL (45s) sits between job timeout and retry_after (asserted in `test_job_timing_invariants`).
* The worker timeout is the process-level kill; the job timeout lets Laravel fail the job cleanly first. If `retry_after` were *shorter* than the job runtime, Redis would hand the same job to a second worker while the first is still running it, meaning two workers on one attempt. So `retry_after` must exceed the longest possible run; a crashed worker's job then reappears after 90s.
* Avoiding two workers on one long-running attempt: (1) `retry_after` > worker timeout, so a live run is never redelivered; (2) `WithoutOverlapping` per profile with `expireAfter` just above the job timeout, so the duplicate is dropped; (3) the revision-guarded locked write makes a duplicate harmless even if (1) and (2) both fail. Redis delivery is at-least-once, so (3) is the real guarantee; the first two reduce wasted work.

## 4. Before / after (same workload, `docs/evidence/workload-*.json|txt`)

Workload (`php artisan workload:run`, 60s, 4 Horizon workers): **Account A** has 30 profiles (150k likes): a burst of 30 jobs at t=0 and again every 10s. The upstream answers A with 429 (80%) or empty-body 500 (20%) until t=25s, then recovers. **Account B** has 10 profiles (80k likes), due every 3s, always healthy. At t=10s the upstream flips every profile to the new response shape. "Valid refresh" = job reported success **and** HTTP 200 **and** likes > 0 (true upstream likes are non-zero).

| | before (legacy) | after (fixed) |
|---|---|---|
| A: jobs reported "success" / **valid refreshes** | 124 / **0** | 120 / **120** |
| B: jobs reported "success" / **valid refreshes** | 124 / **10** | 193 / **193** |
| false successes (A+B) | 238 | 0 |
| B valid refreshes while A was rate-limited (t<25s) | 10 | 80 |
| attempts (upstream calls) per valid refresh (A / B) | n/a (0 valid) / 12.5 | 1.07 / 1.00 |
| max oldest-waiting-job age A / B | 26s / 23s | 28s / 5s |
| first valid refresh for A after limit cleared | never | t=26s (1s after) |
| profiles with likes 0/null at end | **40 of 40** | **0 of 40** |
| likes ≠ upstream truth at end | 40 | 0 |
| duplicate usernames / failed_jobs | 0 / 0 | 0 / 0 |
| profiles showing failure details | 0 (failures invisible) | 8 (the ones that hit 429/500; their likes are intact) |

Reading it honestly:
* "Before" isn't a clean delay measurement: legacy "finishes" quickly because it treats failures as success, so its job ages look fine while all data is wrong. The useful number is valid refreshes: 10 vs 193 for B, 0 vs 120 for A.
* `attempts per valid refresh` above counts real upstream attempts (`refresh_attempts` / upstream HTTP calls); queue-level `release()` deferrals during cooldown/cap do not call upstream and are logged separately as `deferred_cooldown` / `deferred_cap`.
* A's oldest-waiting age (28s) is the rate-limit window itself. It cannot be below the length of the outage; the point is it drops back to 0 within a second of recovery and B never waits more than 5s.
* Numbers move ±10–15% between runs (timing); the *shape* (0 valid vs all valid, B unaffected) is stable. I ran the fixed mode several times while tuning (the cap went 2 → 3, backoff changed from attempt-indexed to failure-count-indexed after a profile of the logs showed 429 deferrals eating the retry budget). These tables are from the captured runs in `docs/evidence/workload-*.json`.

**Log trace** (`docs/evidence/log-trace.txt`): profile 5 / account 1: deferred ×3 during cooldown → 429 on attempt 4 → cooldown 7s → attempt 5 `success` rev 2 → next cycle clean. Every line carries `account_id, profile_id, job_uuid, attempt, event, outcome, http_status`. Zero occurrences of the upstream token in logs (`RedactSecrets` processor + test; token is only sent as a header).

### Replay after the DB write (worker dies before ack)
`RedisReplayTest` uses a real Redis queue: reserve the job → run its handler (DB commit) → *don't delete* → expire the reservation → Redis redelivers (`attempts()==2`) → run through the real worker path. Result: still 1 profile, likes/revision unchanged, attempts `['success','unchanged']`.
**Proves:** redelivery of an already-applied job is harmless. **Does not prove:** survival of a real `SIGKILL` (I moved the reservation's score instead of killing a process; the actual 90s timing is not exercised), a crash between the HTTP response and the commit (that is just a refetch; revision makes it safe, untested), or Redis failover losing queued jobs (the DB claim ages out after 45 min and the scheduler re-enqueues, covered by `test_a_lost_claim_is_retaken_after_the_ttl`).

## 5. Next scaling limit (50M jobs/day ≈ 579/s average)

Average only: size for **peak** (likely 3–10× if refreshes cluster at the 24/72h boundaries and after deploys/outages, when the whole backlog is due at once).

**Measure first:** peak and p99 arrival rate per minute and the due-backlog size after an outage; job duration p50/p99 (concurrency = rate × duration, Little's law: 579/s × 0.5s ≈ 290 busy workers on average, before retries); retry amplification (attempts per valid refresh, currently 1.0–1.07; if the real 429 rate is 20% the load is ≥1.25×); Postgres write rate, lock waits, WAL, autovacuum on `profiles`; Redis ops/s, memory, latency; upstream limits per account and per IP; distribution of jobs per account (top 1%).

**Likely first bottleneck:** upstream rate limits on the biggest accounts (a hard external ceiling no worker count fixes), then Postgres. Each job today does a transaction with a row lock plus an insert into `refresh_attempts`: ~2 writes × 579/s ≈ 1.2k writes/s average, ~10k/s at peak, on one table that grows ~50M rows/day. The attempts table is the first thing that will hurt (bloat, index maintenance, vacuum), long before the 120k-likes row lock does.

**Evidence to collect:** `pg_stat_statements`, `pg_stat_user_tables` (n_dead_tup, autovacuum lag), lock wait events, Horizon wait time per queue, per-account 429 ratio, queue age of oldest job vs. arrival rate, Redis `INFO` latency.

**First change:** (1) stop writing an attempts row for the unchanged/stale/success path. Keep full rows for failures only and aggregate success counts (metrics/StatsD); skip the `UPDATE` entirely when nothing changed except `last_success_at` (batch those); (2) partition `refresh_attempts` by day and drop old partitions; (3) token-bucket per account instead of the cooldown heuristic once real limits are known. None of this is verified at scale; my local run is 40 profiles and 4 workers, which says nothing about 50M/day.

## 6. Remaining limits, priorities & known gaps

**Prioritization:** Within the time box, I prioritized provable data protection (strict validation, transactional revision guard, forked-process concurrency tests, Redis replay), per-account queue isolation, and repeatable before/after evidence over reverse-engineering OnlyFans's Cloudflare/session-signing layer or running synthetic multi-node load tests.

**What remains unfinished or limited:**
* **Fake upstream only:** real `onlyfans.com` auth/signing, Cloudflare handling, and real rate-limit shapes are unverified. `ProfileClient` supports configurable auth headers (`UPSTREAM_TOKEN`, `UPSTREAM_APP_TOKEN`, `UPSTREAM_X_BC`, `UPSTREAM_COOKIE`) and streams responses with a 1 MiB cap, so pointing it at a real proxy/gateway requires no code change.
* **Local tuning only:** per-account cap (`3` of `4` workers) and cooldown (`3–8s` when `Retry-After` is absent) are tuned for the local 4-worker pool, not derived from production limits. Cooldown is account-wide; in production, 429s may be per-IP or per-endpoint.
* **Funnel slot lease:** held by a TTL (45s) rather than a fencing token; a job running > 45s could allow a 4th concurrent job for that account (bounded by the 30s job timeout, not mathematically eliminated).
* **Permanent failures & dead-lettering:** `RedisReplayTest` exercises a permanent `404` end-to-end on a real Redis queue job (`$job->fire()` → `failed()` → claim released + 6h backoff), but permanent failures were not run through a live Horizon supervisor writing to `failed_jobs`, and a permanently invalid profile retries every 6h indefinitely with no alerting or dead-letter cap.
* **Production hardening left out of scope:** Horizon's `viewHorizon` gate is empty (open in `local`, locked in `production` until emails/roles are added); UI is a minimal table; Scout uses the `database` driver (fine locally, not for 50M/day scale).

### Live OnlyFans.com retrieval (implemented adapter & remaining live-env dependencies)

**Why local data is used for verification:**
The brief asks to *"retrieve full profile information from `onlyfans.com/madison420ivy` without burning too much RAM"*, while also requiring deterministic reproduction of a specific upstream incident (`likes` → `profile.likes`, `revision: 10 → 11`, HTTP 429 without `Retry-After`, empty-body 500). OnlyFans has no publicly documented, unauthenticated API — direct requests hit Cloudflare protection and require dynamic request-signing headers (`sign`, `time`, `app-token`, `x-bc`, plus session cookies for non-public fields). Because live credentials/proxy egress were not provided (and calling FansAPI's own hosted API would neither test building the fetcher nor reproduce the incident), local runs use `FakeUpstreamController`.

**What is implemented now (ready to point at a live upstream or internal gateway via env):**
* **Pluggable `UpstreamDriver` & `RequestSigner` (`AppServiceProvider`):** `ProfileClient` implements `UpstreamDriver` and delegates header/auth generation to `RequestSigner` (`HeaderRequestSigner` by default), so a dynamic signing-rule implementation can be swapped in via DI without changing validation, persistence, or queue code.
* **Live driver config (`.env`):** Switch via `UPSTREAM_DRIVER=live`, `UPSTREAM_BASE_URL`, `UPSTREAM_PATH_TEMPLATE` (e.g. `/api2/v2/users/{username}` or a gateway path), `UPSTREAM_PROXY` (optional HTTP/SOCKS egress proxy), and header secrets (`UPSTREAM_TOKEN`, `UPSTREAM_APP_TOKEN`, `UPSTREAM_X_BC`, `UPSTREAM_COOKIE`, `UPSTREAM_USER_AGENT` — all scrubbed by `RedactSecrets`).
* **Low-RAM, bandwidth-efficient transport:** No headless browsers in PHP workers (~30–50 MB per worker vs. 200–500 MB for Chromium). Sends `Accept-Encoding: gzip, deflate` and streams reads up to `max_response_bytes` (1 MiB), rejecting oversized HTML pages cleanly without OOMing workers.
* **Native field mapping & revisionless fencing:** `ProfileResponseParser` accepts OnlyFans's native `favoritedCount` alongside `likes`. When `UPSTREAM_DRIVER=live` and upstream omits a synthetic `revision`, `ProfileStore` fences out-of-order writes using `profiles.last_fetched_at` (microsecond fetch-start timestamp) inside the `SELECT … FOR UPDATE` transaction.
* **Challenge detection & global circuit breaker (`UpstreamCircuitBreaker`):** HTML/Cloudflare challenge pages (`cf-mitigated: challenge` or Cloudflare HTML on 403/503) are classified as `transient` rather than `permanent`. If `401`/`403`/challenge failures occur across `≥ 3` distinct accounts within 60s (e.g. rotated signing rules), the global circuit breaker opens and `AccountGate` defers jobs cleanly instead of marking healthy profiles permanently failed for 6h. Isolated `404`s remain `permanent` without tripping the breaker.

**What still requires live production infrastructure / clarification:**
1. Supplying a live TLS-impersonating egress proxy (`UPSTREAM_PROXY`) and dynamic signing rules (or pointing `UPSTREAM_BASE_URL` at an internal signing/proxy gateway).
2. Confirming required vs. optional profile fields beyond `likes`/`favoritedCount`, and whether production 429s are enforced per account, per session cookie, or per egress IP (which would extend `AccountCooldown` to key by `(account_id, proxy_pool_id)`).

## 7. Production plan

### First 15 minutes (triage & containment)
Symptom: oldest waiting job age rising, workers reporting completed jobs, profiles showing stale/zero data, **no recent application deploy**.
1. **Confirm scope & root cause (0–5 min):**
   * Check deploy history (none → upstream change or external throttling).
   * Query `refresh_attempts` outcome/status distribution for the last hour and compare `last_success_at` vs `last_attempt_at` per account.
   * Check Horizon oldest-job age and wait times per queue, plus per-account 429/5xx ratios.
   * Sample a raw 200 response from upstream (outside production logs) to confirm the payload shape change (`profile.likes` vs top-level `likes`).
2. **Stop the bleeding (5–10 min):**
   * Pause the scheduler (`profiles:schedule`) immediately so no new work piles up.
   * If the broken legacy handler is still active, **stop/pause queue workers** so they stop overwriting valid `likes` with `0` and pushing corrupted profiles 72h out.
   * Snapshot `profiles` (`pg_dump -t profiles`) before any repair writes.
3. **Identify damage & mitigate (10–15 min):**
   * Find corrupted rows: `SELECT count(*) FROM profiles WHERE likes = 0 AND last_success_at >= '<incident_start>';` and diff against the last pre-incident backup/snapshot to restore valid baselines if needed.
   * Mitigate traffic: lower per-account concurrency for rate-limited accounts and prepare the fixed build for canary rollout.

### Rollout
1. Keep the scheduler paused and deploy the fixed build.
2. Run additive migrations (in production, create the partial index `profiles_due_unclaimed_idx` `CONCURRENTLY` to avoid table write locks).
3. Restart Horizon workers (`horizon:terminate`) so long-lived workers load the new code.
4. **Canary:** unpause/enqueue a single healthy account and a single rate-limited account (a few hundred profiles). Watch for 10–15 min: valid-refresh ratio, 429 ratio, oldest-job age, and count of profiles whose `likes` dropped to `0` (must be **0**).
5. **Ramp & repair:** roll out to all accounts, re-enable `profiles:schedule`, and re-queue affected rows (`likes = 0` or stale `last_success_at`) so the fixed parser + revision guard restores current upstream truth.

### Rollback
* **Trigger rollback if:** valid-refresh ratio drops below baseline, any profile's `likes` drops unexpectedly (e.g. >50% drop or unexpected `0` writes), oldest-job age grows for healthy accounts, `failed_jobs` spikes unexpectedly, or Postgres lock waits/CPU spike.
* **How to roll back safely:**
  * **Never roll back directly to the broken pre-fix handler with workers running** — it lacks validation and the revision guard and would re-corrupt `likes`. First pause the scheduler and stop workers (`horizon:pause` / scale to 0).
  * If rolling back from a later release to a known-good fixed build, redeploy the previous build and restart Horizon; `ProfileStore`'s revision guard ensures older revisions cannot overwrite newer data. Keep additive DB columns/indexes in place (no destructive `migrate:rollback`).

### Verify recovery
* Oldest waiting job age returns to baseline across all healthy accounts (and drops immediately after rate-limit windows clear).
* Per-account valid refreshes/min matches arrival rate; `last_success_at` advances for every active account.
* Zero unexpected `likes = 0` writes since deploy; `false_successes = 0`.
* `profiles_with_failure_details` reflects only genuine upstream errors, with last valid `likes` and `revision` intact.
* 429 ratio stabilizes/falls once `AccountCooldown` engages, and `failed_jobs` remains flat.

## Time spent
About 6.5 hours wall-clock including environment setup (Docker/PHP 8.4/Laravel 13 from scratch, no PHP on the host), incident reproduction, data-protection & queue-isolation fixes, before/after workloads, and a final review/hardening pass. Not done: real OnlyFans.com integration (Cloudflare/session signing), a real `kill -9` demonstration, and load testing beyond 40 profiles.
