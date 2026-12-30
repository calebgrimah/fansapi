# AI.md

## Tools used
* **Claude Code** and **Antigravity** helped generate, review, and harden the Laravel code, PHPUnit tests, and documentation from a plan I approved.
* **Docker Compose** ran the entire PHP 8.4 / Laravel 13 / Postgres 17 / Redis 7 / Horizon stack locally.

## What I checked (by running it, not just reading it)
* The full **82-test suite** (`350 assertions`): red before the fix (`20 failed`, saved in `docs/evidence/red-run.txt`) and green after (`82 passed`, saved in `docs/evidence/green-run.txt`), including `LiveAdapterTest` covering `favoritedCount`, `last_fetched_at` fencing, Cloudflare HTML challenge classification, `UpstreamCircuitBreaker`, and swappable `RequestSigner`.
* The repeatable 60s two-account **before/after workload** (`workload:run --mode=legacy` vs `--mode=fixed`), plus the structured log trace (`docs/evidence/log-trace.txt`) and grep for the upstream token in logs (`0` hits).
* **Real concurrency & Redis queue behaviour:** `ConcurrencyTest` forks 8 OS processes against Postgres (no mocks); `RedisReplayTest` exercises real Redis queue reservation expiry/redelivery and end-to-end permanent failure (`404` → `failed()`).

## Incorrect or weak suggestions caught while building & reviewing
* **Stacked `Http::fake()` stubs:** the first test helper called `Http::fake()` repeatedly; Laravel matches the *first* registered stub, silently ignoring later fakes. Fixed by swapping in a fresh `Http\Factory` per call.
* **Reversed array-merge precedence in `Profile::ensure()`:** defaults were merged as `$defaults + $attributes`, silently discarding caller-supplied `next_refresh_at`. Caught by `SchedulingTest`.
* **Retry budget burned by 429 deferrals:** the first design used Laravel's `tries`/`maxExceptions`, causing jobs to exhaust retries simply from waiting out cooldown `release()`s. Replaced with `tries = 0`, `retryUntil` (30 min), and per-outcome failure counts from `refresh_attempts`. Also raised the per-account concurrency cap from `2` to `3` (of `4` workers) after workload runs showed idle workers.
* **Flattering legacy metric:** the workload's first "valid refresh" counter counted any job marked `success`, which flattered the broken handler; tightened to require HTTP 200 and `likes > 0`.
* **Partial-batch claim leak in `RefreshScheduler`:** on a mid-batch Redis dispatch error, the first implementation only cleared `refresh_queued_at` for the single failing row, stranding the rest of the batch for 45 minutes. Fixed to release all remaining undispatched IDs in the batch and covered with a regression test.
* **Middleware ordering & stream closing:** `WithoutOverlapping` initially ran *after* `AccountGate` (letting duplicate jobs touch funnel slots before being dropped) — reordered to run first. Also caught a `Stream is detached` bug when closing seekable `Http::fake()` streams in the bounded response reader; fixed to only close non-seekable network streams.
* **Secret redaction gaps:** `RedactSecrets` initially skipped `Throwable` objects in `$context['exception']` and was only attached to the JSON log channels; extended to scrub `Throwable` context and wired onto `single`, `daily`, and `stderr` channels too.

## What I have not verified
* Live traffic against `onlyfans.com` directly: the live HTTP adapter (`ProfileClient` + `RequestSigner` + `UpstreamCircuitBreaker` + `last_fetched_at` fencing + `favoritedCount`) is implemented and verified in `LiveAdapterTest` and ready to use by setting `UPSTREAM_DRIVER=live` and live credentials/gateway values in `.env`, but no live OnlyFans credentials or residential proxy were executed locally.
* Performance or Postgres/Redis bottlenecks beyond the local 40-profile / 4-worker workload.
* A real OS `SIGKILL` (`kill -9`) on a live Horizon worker mid-transaction (`RedisReplayTest` simulates redelivery by expiring the Redis reservation score).
* Horizon auto-scaling (`balance => false` fixed pool used) and the Horizon dashboard behind a production auth gate.
* Whether real upstream 429 rate limits are enforced per account, per IP, or per endpoint.
* I have not line-by-line audited every Laravel scaffolding file as closely as the core write and queue path (`ProfileClient`, `ProfileResponseParser`, `ProfileRefresher`, `ProfileStore`, `RefreshScheduler`, `RefreshProfile`, `AccountGate`, `UpstreamCircuitBreaker`, `RedactSecrets`), which I can explain end-to-end.
