# AI.md

## Tools used
* **Claude Code** and **Antigravity** assisted with generating, reviewing, and hardening the Laravel code, tests, and docs from my plan.
* **Docker Compose** ran PHP 8.4, Laravel 13, Postgres 17, Redis 7, and Horizon locally.

## What I checked (by execution)
* **82-test suite (350 assertions):** red before the fix (`20 failed`, `docs/evidence/red-run.txt`) and green after (`82 passed`, `docs/evidence/green-run.txt`), including `LiveAdapterTest`, 8-process forked Postgres `ConcurrencyTest`, and real Redis `RedisReplayTest`.
* **60s before/after workloads** (`workload:run --mode=legacy` vs `fixed`), structured log trace (`docs/evidence/log-trace.txt`), and grep for `UPSTREAM_TOKEN` in logs (`0` hits).

## Incorrect or weak suggestions caught
* **Stacked `Http::fake()` stubs:** repeated `Http::fake()` calls were silently ignored (first stub wins); fixed by swapping in a fresh `Http\Factory`.
* **Reversed array-merge order in `Profile::ensure()`:** `$defaults + $attributes` discarded caller `next_refresh_at`; caught by `SchedulingTest`.
* **429 deferrals burning `tries`:** switched from `tries`/`maxExceptions` to `tries = 0` + `retryUntil` + per-outcome counts from `refresh_attempts`, and tuned account cap 2 → 3.
* **Flattering legacy metric:** tightened "valid refresh" to require HTTP 200 and `likes > 0`.
* **Partial-batch claim leak in `RefreshScheduler`:** mid-batch Redis errors only cleared 1 row instead of all remaining undispatched rows; fixed and tested.
* **Middleware order & stream detachment:** moved `WithoutOverlapping` ahead of `AccountGate` so duplicates don't consume funnel slots; stopped closing seekable `Http::fake()` streams in `ProfileClient`.
* **Secret redaction gaps:** extended `RedactSecrets` to scrub `Throwable` objects in `$context['exception']` and attached it to `single`, `daily`, and `stderr` channels too.

## What I have not verified
* Live traffic against `onlyfans.com` (the live adapter is implemented and tested in `LiveAdapterTest` for `.env` gateway/credentials, but no live credentials/proxy were run locally).
* Scale beyond 40 profiles / 4 workers, a real OS `SIGKILL` mid-transaction, Horizon auto-scaling, production Horizon auth gate, and whether live 429s are per account, IP, or endpoint.
* Boilerplate/scaffolding files were not audited line-by-line as closely as the core pipeline (`ProfileClient`, `ProfileResponseParser`, `ProfileRefresher`, `ProfileStore`, `RefreshScheduler`, `RefreshProfile`, `AccountGate`, `UpstreamCircuitBreaker`, `RedactSecrets`), which I can explain end-to-end.
