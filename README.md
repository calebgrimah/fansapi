# FansAPI Profile-Refresh Service (Laravel 13, Redis, Horizon, Postgres)

Fetches creator profiles (`madison420ivy`), protects **last valid** data when upstream fails or changes shape, and isolates rate-limited accounts on a shared Horizon queue.

> **Upstream note:** No live `onlyfans.com` credentials/proxy were provided (Cloudflare + dynamic signing). Local runs use `FakeUpstreamController` + fixtures so the incident is 100% repeatable; the live HTTP adapter (`UPSTREAM_DRIVER=live`) is implemented and tested in `LiveAdapterTest` (see §5).

## Quick start

Docker only (no host PHP/Redis/Postgres). Run `make help` for all shortcuts; details in [docs/LOCAL_DEV.md](docs/LOCAL_DEV.md).

```bash
make setup      # .env, build, composer install, start stack, key, migrate + seed
make verify     # 82 PHPUnit tests (350 assertions) + log secret-leak check
make demo       # seed madison420ivy, refresh it, print DB snapshot & URLs
make workload   # 60s before (legacy) and after (fixed) two-account workloads
```
UI: http://localhost:8000 (profiles + Scout search `?q=`) · Horizon: http://localhost:8000/horizon · Logs: stderr + `storage/logs/fansapi.jsonl`.

| Command | Purpose |
|---|---|
| `make setup` / `make demo` | One-command setup / seed + refresh `madison420ivy` + print DB & URLs |
| `make verify` / `make test` | Full 82-test suite (+ token-leak check on `fansapi.jsonl`) |
| `make test-red` / `test-live` / `test-concurrency` / `test-replay` | Legacy bugs / live adapter / 8-process Postgres race / Redis redelivery & 404 |
| `make refresh [u=name]` / `refresh-async` | Run sync refresh or enqueue via Horizon (sets `refresh_queued_at`) |
| `make workload` | Runs `workload-legacy` then `workload-fixed` (auto-stops scheduler) |
| `make db-profiles` / `logs-app` / `restart` / `zip` | Inspect DB / tail JSON logs / reload Horizon / build `Caleb_Grimah.zip` |

### Key `.env` variables (see `.env.example`)
* **Core:** `FANSAPI_MODE` (`fixed`\|`legacy`), `UPSTREAM_DRIVER` (`fake`\|`live`), `UPSTREAM_BASE_URL`, `UPSTREAM_PATH_TEMPLATE` (`/api2/v2/users/{username}`), `UPSTREAM_TOKEN` (Bearer header, redacted from logs).
* **Live gateway (optional, set with `UPSTREAM_DRIVER=live` + `make restart`):** `UPSTREAM_PROXY` (HTTP/SOCKS egress), `UPSTREAM_REQUIRE_REVISION` (defaults `true` for `fake`, `false` for `live`), `UPSTREAM_USER_AGENT`, `UPSTREAM_APP_TOKEN`, `UPSTREAM_X_BC`, `UPSTREAM_COOKIE` (all auth headers scrubbed by `RedactSecrets`).
* **Queue/Search:** `REDIS_QUEUE_RETRY_AFTER=90`, `SCOUT_DRIVER=database`, `FANSAPI_FAKE_UPSTREAM` (auto-enabled in `local`/`testing` only).

## 1. The incident & reproduction

Reconstructed legacy handler (`app/Legacy/LegacyProfileHandler.php`): `$likes = $json['likes'] ?? 0;`, then stamps `last_attempt_status = 'success'` and `last_success_at = now()` on every response, ignoring `revision` and sleeping inline on `429`.

`IncidentReproductionTest` pins all 5 failures (starting at `likes = 120,000`, `revision = 10`):

| Upstream returns | Stored likes | Status | Bug |
|---|---:|---|---|
| Old format, rev 11, likes 121000 | 121,000 | success | Worked before contract change |
| **New format** `{revision:11, profile:{likes:121000}}` | **0** | "success" | Missing top-level `likes` defaulted to `0`; revision ignored |
| HTTP 429 / HTTP 500 (empty body) | **0** | "success" | Error body has no `likes` → zeroed + rescheduled 72h out |
| Older rev 10 arriving after rev 11 | 120,000 | success | No ordering check; regressed newer data |

Because workers slept inline on 429 without per-account caps, one rate-limited account pinned all 4 workers while healthy accounts aged in the queue. **Evidence:** `docs/evidence/red-run.txt` (**20 failed, 6 passed**) → `docs/evidence/green-run.txt` (**82 passed, 350 assertions**).

## 2. The fix (data protection & queue isolation)

* **Bounded HTTP client (`ProfileClient` + `RequestSigner`):** Streams reads with a 1 MiB cap (`max_response_bytes`), sends `Accept-Encoding: gzip, deflate`, parses `Retry-After`, supports `UPSTREAM_PROXY`, and detects Cloudflare/HTML challenges (`cf-mitigated` or Cloudflare HTML on 403/503).
* **Strict validation (`ProfileResponseParser`):** Accepts top-level `likes`, `profile.likes`, or OnlyFans-native `favoritedCount`, plus full metadata (`name`, `about`, `avatar`, `header`, `postsCount`, `photosCount`, `videosCount`, `subscribePrice`, `isVerified`, `location`, `website`). Explicit `0` is valid; missing, `null`, negative, float, bool, or text are rejected. If `profile` exists, reads only from it (no fallback).
* **Single transactional writer (`ProfileStore`):** `SELECT … FOR UPDATE` on `profiles`; compares `revision` (or `last_fetched_at` fence when `UPSTREAM_DRIVER=live` omits `revision`) and atomically updates `profiles`, inserts `refresh_attempts` (with actual HTTP status), and clears `refresh_queued_at`. Newer → `success`; same → `unchanged` (advances schedule); older → `stale` (discarded). Failures never touch `likes`, `revision`, or `last_success_at`, keeping `last_attempt_*`, `last_success_at`, and `last_failure_*` distinct.
* **Duplicates & scheduling:** `UNIQUE(username)` + `Profile::ensure()` (`INSERT … ON CONFLICT DO NOTHING`). Cadence: `likes > 100,000` → 24h; `≤ 100,000` (incl. `100,000`) → 72h. `RefreshScheduler` claims due rows via `UPDATE … FOR UPDATE SKIP LOCKED RETURNING` backed by a partial index (`WHERE refresh_queued_at IS NULL`); mid-batch Redis errors release all remaining claims; claims >45m are retaken.
* **Security:** `/fake-upstream/...` gated to `local`/`testing`; `RedactSecrets` + `TapRedactSecrets` scrub tokens, cookies, auth headers, and `Throwable` context across all log channels.

### Retry policy, isolation & timeouts

| Outcome | Action | Limit |
|---|---|---|
| 429 | Per-account cooldown (`Retry-After` clamped ≤300s, else random 3–8s) + `release()` with jitter | `retryUntil` 30m (`tries = 0`) |
| Timeout / oversized / 5xx / HTML challenge | Jittered exponential backoff (3–5s, 6–10s, 12–20s) | 4 failures → `failed()` (15m backoff) |
| 2xx invalid body | Same backoff | 2 failures → `failed()` (15m backoff) |
| 401/403 across ≥3 accounts in 60s | Trips global `UpstreamCircuitBreaker` → `AccountGate` defers jobs cleanly | Until breaker clears (30s) |
| Isolated 4xx (e.g. 404) | `fail()` immediately, reschedule 6h out | None |

**Middleware order:** `WithoutOverlapping("profile-{id}")` runs **first** (drops duplicate profile jobs immediately), then `AccountGate` (global breaker check → per-account cooldown check → Redis funnel capped at **3 of 4 workers** per account, releasing overflow 1–2s without sleeping).

**Timeout invariants** (asserted in `test_job_timing_invariants`): `HTTP 10s < job 30s < worker 35s < overlap lock 45s < Redis retry_after 90s`. `retry_after > worker timeout` ensures Redis never redelivers a still-running job; `WithoutOverlapping` drops duplicates; `ProfileStore`'s locked revision/timestamp guard makes at-least-once redelivery harmless even if both fail.

## 3. Before / after workload (`docs/evidence/workload-*.json`)

60s run, 4 Horizon workers: **Account A** (30 profiles, 150k likes; burst every 10s; 80% 429 / 20% empty-500 until t=25s) and **Account B** (10 profiles, 80k likes; due every 3s; always healthy). All profiles flip to `profile.likes` at t=10s. *Valid refresh* = reported success + HTTP 200 + `likes > 0`.

| Metric | Before (legacy) | After (fixed) |
|---|---:|---:|
| A: reported / **valid refreshes** | 124 / **0** | 120 / **120** |
| B: reported / **valid refreshes** | 124 / **10** | 193 / **193** |
| False successes (A + B) | 238 | **0** |
| B valid refreshes while A rate-limited (t < 25s) | 10 | **80** |
| Upstream attempts per valid refresh (A / B) | n/a / 12.5 | **1.07 / 1.00** |
| Max oldest-waiting-job age (A / B) | 26s / 23s | **28s / 5s** |
| First valid refresh for A after limit cleared | never | **t=26s (+1s)** |
| Profiles zeroed or wrong vs. truth at end | **40 / 40** | **0 / 40** |
| Profiles with failure details intact | 0 | 8 (likes intact) |

Legacy "finishes" fast only because it stamps errors as success; A's 28s max age is the 25s outage window itself and drops to 0s within 1s of recovery while B stays ≤5s. Queue-level cooldown deferrals don't call upstream and are logged separately (`docs/evidence/log-trace.txt` shows profile 5 / account 1 across deferrals → 429 → recovery with `account_id, profile_id, job_uuid, attempt, event, outcome, http_status` and `0` token leaks).

**Replay after DB write (`RedisReplayTest`):** Reserves a real Redis job → commits DB write → skips ack → expires reservation → Redis redelivers (`attempts == 2`) → runs through worker path. Result: 1 profile, likes/rev intact, outcomes `['success','unchanged']`. **Proves:** idempotent redelivery. **Does not prove:** real `SIGKILL` mid-transaction, actual 90s wall-clock wait, or Redis failover (handled by 45m claim TTL recovery in `SchedulingTest`).

## 4. Next scaling limit (50M jobs/day ≈ 579/s avg)

Average hides **peak** (3–10× at 24h/72h boundaries and post-outage backlogs).
* **Measure first:** peak/p99 arrivals & backlog depth; job duration p50/p99 (Little's law: `579/s × 0.5s ≈ 290` busy workers before retries); retry amplification; Postgres write rate/WAL/lock waits/autovacuum; Redis ops/s & latency; per-account & per-IP 429 rates; top-1% account skew.
* **Likely bottlenecks:** (1) upstream rate limits on the largest accounts, then (2) Postgres — ~2 writes/job ≈ 1.2k writes/s avg (~10k/s peak) and 50M rows/day into `refresh_attempts` (bloat, index maintenance, vacuum).
* **Evidence to collect:** `pg_stat_statements`, `pg_stat_user_tables` (`n_dead_tup`, autovacuum lag), lock waits, Horizon wait times, per-account 429 ratio, oldest-job age vs. arrivals, Redis `INFO` latency.
* **First changes:** (1) stop inserting `refresh_attempts` on healthy/unchanged runs (emit metrics/StatsD, log full rows for failures only) and batch `last_success_at`-only updates; (2) daily-partition `refresh_attempts` and drop old partitions; (3) replace cooldown heuristic with per-account/per-IP token buckets once real limits are measured. *(Local 40-profile / 4-worker run is not proof of 50M/day capacity.)*

## 5. Remaining limits, priorities & live retrieval

**Prioritization:** Within the time box, I prioritized provable data protection (validation, transactional revision/timestamp guard, 8-process concurrency, Redis replay), queue isolation, and repeatable before/after evidence over live OnlyFans proxy/signing setup or multi-node load tests.

* **Live adapter ready, live traffic unverified:** `ProfileClient` + `RequestSigner` + `UpstreamCircuitBreaker` + `last_fetched_at` fencing + `favoritedCount` are built and tested (`LiveAdapterTest`). Pointing at an internal gateway only needs `.env` (`UPSTREAM_DRIVER=live`, `UPSTREAM_BASE_URL`, `UPSTREAM_PROXY`, auth headers); calling `onlyfans.com` directly also requires binding a dynamic `RequestSigner` in `AppServiceProvider` and a TLS-impersonating egress proxy.
* **Known limits:** Concurrency cap (3/4) and cooldowns are tuned locally; funnel slot uses a 45s TTL rather than a fencing token; permanent failures were tested end-to-end on Redis (`RedisReplayTest`) but not through a live Horizon supervisor writing `failed_jobs`, and permanently invalid profiles retry every 6h with no dead-letter alerting; Horizon's `viewHorizon` gate needs production emails/roles; Scout uses the `database` driver locally.

## 6. Production plan

* **First 15 minutes:** Confirm no recent deploy → check `refresh_attempts` outcomes, `last_success_at` vs `last_attempt_at`, Horizon oldest-job age, and per-account 429/5xx ratios; sample a raw 200 payload to confirm shape change. **Contain:** pause `profiles:schedule`, stop legacy workers if still running, snapshot `profiles` (`pg_dump -t profiles`), and identify corrupted rows (`likes = 0 AND last_success_at >= <incident_start>`).
* **Rollout:** Keep scheduler paused → deploy fix + additive migration (create partial index `CONCURRENTLY` in prod) → `horizon:terminate` → canary 1 healthy + 1 rate-limited account for 10–15 min (verify 0 zero-likes writes) → ramp all accounts → re-enable scheduler → re-queue zeroed/stale profiles.
* **Rollback:** Trigger if valid-refresh ratio drops, unexpected `likes = 0` or >50% drops appear, healthy-account job age rises, or `failed_jobs`/DB locks spike. **Never roll back to the broken legacy handler with workers running** — pause scheduler and workers first. Keep additive DB columns/indexes (no destructive `migrate:rollback`).
* **Verify recovery:** Oldest-job age back to baseline; valid refreshes/min = arrivals; `last_success_at` advancing per account; zero `likes = 0` regressions; 429 ratio stabilized; `failed_jobs` flat.

## Time spent
~6.5 hours wall-clock including Docker/PHP 8.4/Laravel 13 setup, incident reproduction, data-protection & queue-isolation fixes, live adapter contracts, before/after workloads, and verification.
