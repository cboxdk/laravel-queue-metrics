# Changelog

All notable changes to `laravel-queue-metrics` will be documented in this file.

## v3.5.3 — Pending queues stay discoverable - 2026-11-28

A queue with jobs that were dispatched but not yet processed no longer disappears from getAllQueuesWithMetrics() and the telemetry snapshot once the raw queued keys expire (the raw TTL, one hour by default). A backlog used to vanish exactly when a queue-backlog alert needed it.

JobQueued now records the queue in the discovery index (aggregated TTL), and the query service reads that index together with the key scan. A drained queue reports zero pending jobs instead of a missing series. Existing data needs no migration.

Validated across PHP 8.3–8.5, Laravel 11–13, standalone Redis and Redis Cluster; Pint, PHPStan and dependency audit pass. A new Redis regression fails on v3.5.2 and passes here.

## v3.5.3 - Pending queues stay discoverable - 2026-11-28

### Fixed

- A queue with jobs that were dispatched but not yet processed no longer disappears from `getAllQueuesWithMetrics()` and the telemetry snapshot once the raw `queued` keys expire (the `raw` TTL, one hour by default). Such a queue was found only through those keys, so a backlog vanished exactly when a queue-backlog alert needed it. `JobQueued` now records the queue in the discovery index, which keeps it for the `aggregated` TTL, and the query service reads that index together with the key scan. A queue that has drained reports zero pending jobs instead of a missing series. Existing data needs no migration.

## v3.5.2 — Correct Redis job sample values - 2026-11-05

Fix Redis job metric samples being read as numeric job IDs instead of their stored duration, memory and CPU values. This could make autoscaling estimate impossible memory requirements and start no workers while jobs waited.

Samples now preserve chronological order and support both jobId:value and legacy numeric members. Existing Redis data needs no migration or deletion.

Validated across PHP 8.3–8.5, Laravel 11–13, standalone Redis and Redis Cluster; Pint, PHPStan and current dependency audit pass. Production read-only evaluation confirmed corrected memory estimates against existing samples.

## v3.5.2 - Redis sample values - 2026-11-05

### Fixed

- Redis duration, memory and CPU samples now read the value after the job ID, preserving oldest-first order and supporting legacy numeric samples. Previously numeric UUID prefixes were interpreted as measurements, which could make queue autoscaling estimate impossible memory requirements and stop workers. Existing stored samples need no migration or deletion.

## v3.5.1 - Legacy discovery sets expire - 2026-10-15

### Fixed

- A legacy discovery set written without a TTL no longer keeps retired queues and job classes listed forever. Versions before v2.0 wrote `{prefix}:discovery:queues` and `{prefix}:discovery:jobs` with no expiry, and v3.5.0 no longer writes those keys, so on an install that came from v1.x every member stayed in `listQueues()` and `listJobs()`, which is what v3.5.0 set out to fix. A reader now gives such a key the `aggregated` TTL the first time it reads it. A legacy key that already has a TTL is left alone.

### Changed

- `queue-metrics:calculate` reads the discovered job list once per run instead of once per queue. On Redis that saves about four round trips for every queue after the first.
- `RedisMetricsStore::expireIfPersistent()` sets a TTL on a key only if it exists and has none.

### Documentation

- The discovery page says that reading discovery prunes it, so the storage connection must be writable (not a read-only replica). It also says that only a job starting marks a queue as seen, and that a scheduler host still on v3.4 does not see entries first seen on v3.5 workers during a rolling deploy.

## v3.5.0 - Discovery that ages out on Redis - 2026-10-14

### Fixed

- Queues and job classes that stop running now drop out of discovery on the Redis driver. Discovery was kept in plain Redis sets whose TTL every job start refreshed for the whole set, so a renamed or deleted job class, or a queue nothing dispatches to any more, stayed in `listJobs()` and `listQueues()` for as long as any other job ran. `queue-metrics:calculate` kept writing snapshots for those queues, `queue-metrics:calculate-baselines` kept visiting them, and `getAggregatedJobMetrics()` (`GET /queue-metrics/jobs/{jobClass}`) kept reporting a job class on queues it had left. Each entry now records when it was last seen and is dropped once it has not been seen for `storage.ttl.aggregated` (7 days by default), the same rule the database driver has applied since v3.4.2. `getAllQueuesWithMetrics()` and `getAllJobsWithMetrics()` find queues by scanning metric keys rather than reading discovery, and are unaffected.

### Changed

- The Redis driver keeps discovery in sorted sets scored by last-seen time, under new keys: `{prefix}:discovery:queues:seen` and `{prefix}:discovery:jobs:seen`. A job start sends `ZADD` and `EXPIRE` where it used to send `SADD` and `EXPIRE`, so the number of commands per job is unchanged. Every discovery command touches a single key, so this works on Redis Cluster. The member formats are unchanged.
- `RedisMetricsStore::isSet()` reports whether a key exists and holds a plain set, for phpredis and predis alike.
- The architecture page describes the storage stores and database tables the package actually ships. It previously described a `StorageDriver` interface, a null driver and job-metrics tables that do not exist. A new [Queue and Job Discovery](docs/advanced-usage/discovery.md) page covers discovery, its retention and the upgrade.

### Upgrading

- No action is needed, including for rolling deploys. v3.5.0 stops writing the old plain-set keys `{prefix}:discovery:queues` and `{prefix}:discovery:jobs`, but still reads them and merges them with the new sorted sets, so entries that v3.4 workers still write are not lost. Only v3.4 workers refresh the old keys' TTL, so they expire at most one `aggregated` TTL after the last v3.4 worker started its last job. Until then, an entry that exists only in an old key is still listed, as in v3.4. To drop the old keys sooner, `DEL` them once every worker runs v3.5.0. Each queue or job class that only they listed is discovered again when its next job starts.
- Rolling back to v3.4 reads only the old keys, which v3.5.0 did not update, so after a rollback discovery lists only what is still in them until each queue and job class runs again.

## v3.4.2 - Self-failed jobs, nested sync jobs and discovery cleanup - 2026-10-14

### Fixed

- A job that fails itself with `$this->fail()` and returns normally is no longer counted as both failed and completed. Laravel raises `JobProcessed` after `JobFailed` in that case, because `fire()` returned without throwing; the failure listener had already recorded the job and consumed its start time, so the job was recorded a second time as a completion with a 0 ms duration — inflating throughput, diluting the failure rate and dragging average duration down. Processed events for a job that has failed are now ignored.
- A job dispatched synchronously from inside another job no longer wipes out the outer job's duration. The sync driver gives every job an empty job ID, so both jobs shared one entry in the in-process start-time, CPU and memory caches: the inner job's start overwrote the outer job's, and the inner job's completion consumed it, leaving the outer job with a 0 ms duration and no CPU or memory delta. Jobs without a driver ID are now keyed by their payload UUID (falling back to the job object's identity), consistently across the processing, processed, failed, exception, timeout and debounce listeners. That key is also the job ID reported in events and stored metrics for such jobs, which was previously an empty string. Sync jobs now carry their payload UUID as `jobId` in metrics events and records instead of an empty string; laravel-queue-monitor uses the same rule from v1.11.3.
- Job discovery no longer keeps a queue name cut at its colon alive forever. Discovery members written before v3.4.1 escaped key segments (`redis:reports:nightly:App\Jobs\Report`) were read back as queue `reports`, and because every job start refreshes the TTL of the whole discovery set they never expired while anything else ran. `listJobs()` now only accepts members that are exactly what the current escaping writes and removes the rest; the next start of that job re-registers it under its escaped key. On the database driver, discovery members (jobs and queues) registered on job start now carry their own TTL instead of refreshing the whole set, so a job class or queue that stops running ages out. The Redis driver's discovery sets still expire as a whole.
- `MetricsKeyBuilder::key()` escapes its segments the way the metrics stores have since v3.4.1, so a key it builds for a queue name containing `:` or `~` matches the key the package actually writes. Keys for names with neither character are unchanged.
- The storage-key documentation describes the `~c`/`~~` escaping of key segments, so keys for a queue name containing `:` can be found with `redis-cli`. The architecture page's key examples now name keys the package actually writes (`queue_snapshot`, `baseline`, `worker:{id}` rather than `queues`, `baselines`, `workers:…`), and the quickstart reads the job metrics hash with `HGETALL` instead of `GET`, which fails on a hash.
- Queue discovery reports an SQS queue configured as a full queue URL (`'queue' => 'https://sqs…/emails'`) by its name, `emails`, matching the name the listeners record metrics under since v3.4.1. It previously reported the URL, which no recorded metric was keyed by.

## v3.4.1 - SQS queue names and real job durations - 2026-10-14

### Fixed

- Job duration is now measured from when the worker started processing the job. It was measured from the payload's `pushedAt`, which is the dispatch time, so with `pushedAt` present (Horizon, or an app that stamps it) every duration included the time the job waited in the queue, and without it every duration was about 0 ms. Average duration, baselines, anomaly detection and per-job-class averages all read this value. The processing start is recorded on `JobProcessing` in a new in-process `JobStartTimeCache`, alongside the existing CPU and memory baselines. A job not seen starting in the same process reports 0 ms.
- Jobs on Amazon SQS are now recorded under their queue name. Laravel's SQS driver gives workers the full queue URL as the job's queue, so processed, failed, duration, exception and timeout metrics were stored under the URL while queued counts were stored under the name, and nothing matched: throughput and processing time read as empty for every SQS queue. Listeners now reduce a queue URL to the queue name, removing the connection's configured `suffix` the way the SQS driver adds it (before `.fifo` on FIFO queues). Queue names that are not URLs are unchanged. Idle worker heartbeats are normalized the same way, and a queue URL on a host with an underscore (a Docker Compose LocalStack service) is recognised as a URL.
- A queue whose name contains a colon (`reports:nightly`) is no longer cut short at the colon. Storage keys join their segments with `:` and were parsed by position, so `getAllQueuesWithMetrics()` reported `reports`, and job discovery split the queue name across the queue and job class. Key segments now escape `:` (and the escape character `~`), and the parsers unescape them. Keys for names with neither character are unchanged; metrics already stored for a name containing `:` or `~` are not read under the new key and age out on their normal TTL. Worker IDs on Horizon contain the supervisor name (`master:supervisor-1`), so Horizon worker heartbeat counters (idle/busy time, jobs processed, peak memory) start from zero once after upgrading; the old entries expire on their normal TTL.
- The test suite no longer fails at random. It ran within a few MB of PHP's 128 MB default — booting Testbench plus PHPUnit's own parser accounts for most of it — so with `executionOrder="random"` some orders exhausted the limit and killed the whole run, reported at whichever test allocated last rather than at the cause. The suite now sets an explicit `memory_limit` of 512 MB, and `ProcessMetricsIntegrationTest` moves RSS with a single 8 MB buffer instead of 100,000 small strings, which cost 18 MB of PHP heap for the same effect. No library code is affected.

## v3.4.0 - Delayed jobs that have come due - 2026-09-15

### Added

- Queue depth now reports `delayedDueNowJobs`: the delayed jobs whose availability time has already passed. Laravel migrates those into the ready set only inside a worker's `pop()`, so on a queue with no worker running they read as neither pending nor reserved and stay in the delayed set indefinitely — invisible to anything deciding whether the queue needs a worker. The count is exposed on `QueueDepthData`, on `QueueMetricsData` as `delayedDueNow`, and as `depth.delayed_due_now` in `getAllQueuesWithMetrics()`. It is read live on every call and deliberately never served from a recorded snapshot, which cannot answer what has come due as of this instant. Drivers that have no separate delayed store report `0`, because a due job there is already pending.

## v3.3.3 - Live health scoring and bounded worker cleanup - 2026-09-07

### Fixed

- `cleanupStaleWorkers()` no longer loads the entire stale-worker set into memory. On a churning fleet — workers SIGKILLed on scale-in never unregister, and the `workers:all` index only shrinks through this command — the unbounded `getSortedSetByScore()` load grew until it exceeded the process memory limit and OOM-killed the scheduled `queue-metrics:cleanup-stale-workers` before it deleted anything, so the index never shrank and every run died the same way. The Redis driver now trims the index server-side (`ZREMRANGEBYSCORE`), which is all it needs because `getActiveWorkers()` reads that index and the per-worker hashes expire on their TTL. The database driver deletes in bounded chunks — the worker hash, index member and active-worker rows together — because its `getActiveWorkers()` reads the active set plus the hash (whose TTL is far longer than the stale threshold), so those must be removed promptly rather than left to expire.
- Health scoring now sees the real queue: `getHealthStatus()` merges live state (depth, oldest job age) into the scored metrics, with live state winning over the snapshot, and attaches the live active-worker count when the queue holds jobs. Previously the score read those fields from the recorded snapshot, which never stores them, so the depth, age, and no-worker penalties could never fire and a queue with a six-figure backlog still reported `healthy` as long as its failure rate was low. A queue with jobs but no snapshot is now scored instead of reported `unknown`; `unknown` is reserved for queues with no snapshot and no jobs.

### Changed

- The health-score rules moved to a shared `HealthScoreCalculator`, removing the duplicated scoring logic in the Database and Redis repositories. The no-worker penalty only applies when worker data is present — an unknown worker count no longer scores like a confirmed zero. Both queue-metrics repositories gained `WorkerHeartbeatRepository` and `HealthScoreCalculator` constructor dependencies (container-resolved; only affects manual construction).

## v3.3.2 - Cluster-safe worker heartbeats - 2026-08-24

### Fixed

- Worker heartbeats are now Redis Cluster-safe. The heartbeat previously ran a multi-key Lua script over the worker hash and the worker index, whose keys hash to different slots, so a multi-shard cluster rejected every heartbeat with `CROSSSLOT`. The script now takes only the worker hash (the read-modify-write that must be atomic) and the index is updated with plain single-key commands afterwards; a missed index update self-heals on the next heartbeat. This closes the known limitation documented in v3.3.0's cluster support.

## v3.3.1 - scanKeys prefix fix, supply-chain gate, and docs restructure - 2026-08-24

### Added

- Redis Cluster documentation page (`docs/advanced-usage/redis-cluster.md`) covering requirements, configuration, behavior differences, and the worker-heartbeat limitation.
- Supply-chain gate: `bin/check-licenses.php` (permissive-licence check over `composer.lock`), `bin/generate-sbom.php` (deterministic CycloneDX 1.5 SBOM, committed as `sbom.json`), composer scripts (`lint`, `license-check`, `sbom`, `qa`), and a Supply Chain CI workflow running `composer audit --no-dev`, the licence gate, and SBOM validation.

### Changed

- Documentation restructured into topic folders: installation moved to `getting-started/`, the configuration reference to `configuration/`, and endpoint security to `security/`, each with a section landing page. The README is titled Cbox Queue Metrics per the branding guidelines.

### Fixed

- `scanKeys()` on the Redis store now strips the Redis connection prefix from its results. The raw-client scan returned keys carrying the prefix (e.g. `laravel_database_`), and every follow-up read or delete through the store re-applied it, so the lookups were double-prefixed and silently missed. In practice `cleanup()` for job metrics, queue snapshots, and baselines, `deleteBaseline()`, and per-job-class baseline reads were all no-ops whenever a connection prefix was configured — which is Laravel's default.

## v3.3.0 - Redis Cluster support and metrics accuracy fixes - 2026-08-24

### Added

- Redis Cluster support for the metrics store (phpredis): `scanKeys()` scans every master node, queue-depth reads use the `{hash tag}` key that Laravel's `RedisQueue` writes on a cluster, and the transaction/pipeline write paths issue commands individually so they work on a slot-routed connection. The single-node connection path is unchanged, and all supported Laravel versions are retained — driving queues on a cluster requires Laravel 13 (earlier `RedisQueue` versions cannot push to a cluster), while cluster-hosted metrics storage works everywhere. Known limitation: worker-heartbeat writes still use a multi-key Lua script that a multi-slot cluster rejects; heartbeats require a single-node (or single-slot) Redis for now.
- Cluster + single-node Redis test coverage, including a CI job that runs the Redis suite against a real 3-master cluster on Laravel 13.

### Fixed

- `getQueueMetrics()` no longer reports `pending`, `oldest_job_age`, `depth`, `scheduled`, and `reserved` as zero whenever a recorded snapshot exists. The snapshot reader now returns only the fields the snapshot actually stores, live queue state wins the merge for state-shaped fields, and `getQueueState()` now reads real depth and job-age numbers from the queue inspector instead of hardcoding zeros. Previously any snapshot (written every collection cycle) zeroed out the live backlog in the reported metrics.
- Eliminated the phantom `default` queue: queue discovery no longer seeds a hardcoded `'default'` name (the real default comes from the connection configs), and jobs dispatched inside a batch are now recorded under the queue carried by the `JobQueued` event instead of a literal `default`. On drivers with named queues (e.g. SQS) the phantom queue was probed every cycle and could cause downstream consumers to act on a queue no producer writes to.
- `getQueueDepth()` now tolerates a queue the driver cannot read (for example an SQS queue that does not exist yet): it reports zero depth and logs once per queue per failure kind per process, instead of letting the driver exception surface as a logged error on every collection cycle. The log level is warning and includes the exception class, so a backend outage being masked as zero depth stays visible in the logs.
- Jobs dispatched without an explicit queue are now recorded under the connection's configured default queue name instead of a literal `default` — the same resolution the queue driver itself performs. This completes the phantom-`default` elimination for plain `dispatch()` calls, where the `JobQueued` event carries no queue name at all.
- The Redis fallback depth path always reported zero with phpredis and predis alike: it guarded on `method_exists()` for `llen`/`zcard`/`lindex`/`zrange`, which is always false on Laravel's Redis connections because commands are proxied through `__call`. The path now uses `RedisQueue::getConnection()`, which also means the queue's actual configured Redis connection is inspected instead of the default one. On Laravel versions without the native queue size methods (< 12.19), depth monitoring for Redis queues was effectively blind.

### Changed

- `getAllQueuesWithMetrics()` now reuses the depth it just measured instead of performing a second full inspector read per queue per cycle, and the depth-to-state mapping is centralized in `QueueDepthData::toQueueStateArray()`.
- `QueueMetricsRepository::getLatestMetrics()` now documents every key as optional — the stored snapshot only contains what the writer records.

## v3.2.1 - Documentation fixes - 2026-07-15

### Fixed

- Corrected a dead link in the API endpoints guide that pointed at a non-existent `prometheus.md`; it now links to the Prometheus integration guide under `advanced-usage/`.

### Changed

- Moved internal planning notes out of the published `docs/` tree and added a requirements page so the documentation renders cleanly on the site.
- Bumped the `cboxdk/laravel-telemetry` dev requirement.

## v3.2.0 - OpenTelemetry integration via laravel-telemetry - 2026-07-06

### Added

- Optional OpenTelemetry integration via `cboxdk/laravel-telemetry` (on by default when installed, `QUEUE_METRICS_TELEMETRY_ENABLED=false` to disable) — observable gauges for queue depth, oldest-job age, throughput, failure rate, active workers, worker counts/utilization and baselines, plus counters and structured OTLP events for health score changes, depth threshold breaches, debounced jobs, worker efficiency and baseline recalculations
- `queue-metrics.telemetry` config block — master toggle, snapshot `cache_ttl`, per-gauge-group toggles and events toggle
- `ProvidesTelemetrySnapshot` contract with cached default implementation — swap it to feed the telemetry gauges from a custom source
- `queue-metrics:doctor` command — reports configuration state and warns when the built-in Prometheus exporter and the telemetry integration expose the same metrics twice
- `memory.avg_incremental` field in job metrics output — reports incremental memory allocation (peak minus baseline) for job-class differentiation
- `memoryIncrementalMb` parameter on `RecordJobCompletionAction::execute()`, repository contract, and job events
- `job_memory_avg_incremental_megabytes` Prometheus gauge
- `job_debounced_total` Prometheus counter
- `expires_at` column on `queue_metrics_sets` table — sets are now auto-cleaned by the cleanup command
- `JobMetricsCollector` and `JobMetricsSnapshot` — shared metrics extraction logic for listeners
- `MemoryConverter` utility — centralizes bytes-to-megabytes conversion
- `DebouncedJobTracker` TTL eviction — prevents unbounded growth in long-running workers
- `HeartbeatThrottleCache` TTL eviction — prevents unbounded growth from stale worker entries
- `LoopingListener` heartbeat throttling — reduces write pressure on high-frequency loop events
- Batch-loaded worker hashes in `DatabaseWorkerRepository::getActiveWorkers()` — eliminates N+1 queries
- Batch upsert for `DatabaseMetricsStore::addToSet()` — eliminates N+1 queries on job start
- `AggregatedJobMetricsData::fromArray()` static factory for DTO consistency

### Changed

- `memory.avg`, `memory.peak`, `memory.p95`, `memory.p99` now report peak RSS (worker's actual memory footprint during job) instead of incremental allocation — restores correct capacity-planning semantics for consumers like queue-autoscale
- `memoryMb` in `JobMetricsCompleted` and `JobMetricsFailed` events now carries peak RSS instead of incremental
- Internal models (`MetricsHash`, `MetricsKey`, `MetricsSet`, `MetricsSortedSet`) and `Authorize` middleware marked `final`
- Error responses from metrics controllers no longer expose class/queue names (generic 404 messages)
- `OverviewQueryService` catch blocks now report exceptions via `report()` instead of silently swallowing
- `CleanupDatabaseCommand` now selects only required columns for sorted set cleanup (reduced memory ~70%)

### Fixed

- queue-autoscale capacity estimates were ~10x too low because `memory.avg` reported incremental allocation (~6 MB) instead of actual worker footprint (~50-80 MB) (#20)
- `ProcessMetrics` tracker leak when persistence throws in `JobProcessingListener` — tracker and snapshot caches are now cleaned up in catch block
- Negative duration values from clock skew — guarded with `max(0.0, ...)`
- CPU baseline calculation (`cpuPercentPerJob`) was dividing ms by 1000 (giving seconds, not percent) — now correctly computes `(cpuTimeMs / durationMs) * 100`

### Migration Guide (v3.1.0 → v3.2.0)

**Memory semantics restored**: `memory.avg` returns to peak RSS (worker footprint during job) for capacity planning. The new `memory.avg_incremental` field provides per-job allocation deltas for differentiation. If you added alerts on `memoryMb` during v3.1.0, those thresholds need to increase back to worker-level values (50-200 MB typical).

**CPU baselines recalculate automatically**: The `cpuPercentPerJob` field in baselines now produces correct percentage values. Existing baselines will update on the next `queue-metrics:baselines` run. No action needed.

**Database migration**: Run `php artisan migrate` to add the `expires_at` column to `queue_metrics_sets`. The migration is idempotent (safe to run multiple times).

## v3.1.0 - Per-job memory now reports incremental allocation, not peak RSS - 2026-04-30

### Breaking Changes

- **`memoryMb` semantics changed** — per-job memory metric now reports incremental memory allocated by the job itself (peak RSS minus baseline RSS at job start), not the entire worker process's peak RSS. A `usleep(150ms)` job now correctly reports ~0 MB instead of ~50-200 MB. (#18)
- **Threshold-based alerts on `memoryMb` need recalibration** — values will be dramatically smaller. Worker-level peak memory remains available via `WorkerHeartbeat.peakMemoryUsageMb` for OOM safeguarding.
- **Same fix applied to `JobFailedListener`** — failed jobs now also report incremental memory. (#18)

### What's New

- **`JobMemorySnapshotCache`** — in-memory cache for per-job memory baselines, with 600-second TTL eviction matching `JobCpuSnapshotCache`. Prevents unbounded growth from never-completing jobs. (#18)

### Migration Guide

If you have alerts or dashboards that threshold on `memoryMb`:

- Old: `memoryMb ≈ 50-200 MB` (entire worker process RSS)
- New: `memoryMb ≈ 0-N MB` (only what the job allocated)
- For OOM monitoring, use `WorkerHeartbeat.peakMemoryUsageMb` instead

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v3.0.1...v3.1.0

## v3.0.1 - Fix per-job CPU metrics - 2026-04-30

### Bug Fixes

- **Fixed per-job CPU time always equaling duration** — `cpuTimeMs` was computed via `delta->cpuUsagePercentage() * duration`, which returns ~100% for busy workers, making every job appear to use a full CPU core. Now uses direct CPU time delta: snapshots cumulative `cpuTimes.user + cpuTimes.system` at job start and end, reports the difference. A `usleep(150ms)` job correctly reports ~5ms CPU instead of ~150ms. (#16)
- **Fixed same bug in `JobFailedListener`** — failed jobs had the identical broken CPU calculation. (#16)
- **Added TTL eviction to `JobCpuSnapshotCache`** — entries from jobs that never complete (killed workers, stuck jobs) are evicted after 600 seconds, preventing unbounded memory growth in long-lived worker processes. (#16)

### What's Not Changed

- **Memory metric unchanged** — `memory_avg` continues to report peak RSS during the job window, which is the correct metric for OOM safeguarding.

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v3.0.0...v3.0.1

## v3.0.0 - system-metrics v3.0 with float CPU cores - 2026-04-29

### What's Changed

- **Upgraded `cboxdk/system-metrics` to `^3.0`** — CPU core counts are now `float` instead of `int`, enabling millicore support for containerized environments (e.g. 200m = 0.2 cores, 1500m = 1.5 cores)
- **Fixed worker CPU measurement** — replaced broken cumulative-time indicator with true delta-based CPU percentage between heartbeats. Values above 100% are valid in multi-core containers
- **Updated health status formatting** — CPU core count displayed with decimal precision for fractional quotas

### Breaking Changes

- Requires `cboxdk/system-metrics ^3.0` (up from `^2.0`)
- CPU core values in API responses (`cores`, `count` fields) are now `float` instead of `int`

## v2.8.0 - CPU time statistics - 2026-04-29

### What's New

#### CPU Time Statistics

Job metrics now include CPU time statistics alongside the existing duration and memory metrics. The new `CpuStats` DTO tracks average, peak, P95, and P99 CPU time in milliseconds for each job class.

```php
$metrics = QueueMetrics::getJobMetrics(ProcessOrder::class);

$metrics->cpu->avg;   // Average CPU time in ms
$metrics->cpu->peak;  // Peak CPU time
$metrics->cpu->p95;   // 95th percentile
$metrics->cpu->p99;   // 99th percentile



```
CPU time is also available in the HTTP API via the `avg_cpu_time_ms` field on job metrics endpoints.

## v2.7.0 - Debounce metrics tracking - 2026-04-27

### What's New

#### Debounce Metrics Tracking (Laravel 13.6+)

Laravel 13.6 introduced debounceable queued jobs via the `#[DebounceFor]` attribute. When a debounced job is superseded by a newer dispatch, it's silently discarded at execution time — but Laravel still fires `JobProcessing` and `JobProcessed` events, which would pollute your performance metrics with ghost ~0ms completions.

This release adds proper handling:

- **Debounced jobs are excluded** from duration/memory/CPU percentiles and throughput — they never actually executed
- **`total_debounced` counter** tracked per job class, visible in API responses and Prometheus (`job_debounced_total`)
- **`JobMetricsDebounced` event** fired for downstream consumers
- **Fully backward compatible** — the listener is conditionally registered only when `Illuminate\Queue\Events\JobDebounced` exists. No impact on Laravel 11/12.

#### New Prometheus Metric

```
laravel_queue_job_debounced_total{job="App\\Jobs\\SyncData",queue="default",connection="redis"} 23




```
#### How It Works

When Laravel fires `JobDebounced` (between `JobProcessing` and `JobProcessed`), the new `JobDebouncedListener`:

1. Marks the job via `DebouncedJobTracker` so `JobProcessedListener` skips performance metrics
2. Records `total_debounced` counter in the repository
3. Fires `JobMetricsDebounced` event for downstream consumers

#### Bug Fixes

- Fixed `toBeFloat()` assertion failure in `ChildProcessTrackingTest` when memory division yields whole number
- Fixed PHPStan level 9 errors (redundant null coalesce on non-nullable `WorkerHeartbeat::$hostname`)

## v2.6.0 - Persistence toggle - 2026-04-09

### What's Changed

- feat: Add `persistence.enabled` config option (`QUEUE_METRICS_PERSISTENCE` env) — when `false`, listeners still instrument jobs and fire `JobMetricsCompleted`/`JobMetricsFailed` events but skip all repository writes; scheduled tasks are not registered; no Redis or database connection is required
- tests: Add 11 tests covering persistence-disabled behavior (events fire, no repository calls, no scheduled tasks)
- docs: Document `persistence.enabled` in configuration reference and events docs

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.5.0...v2.6.0

## v2.5.0 - Database storage driver - 2026-04-09

### What's Changed

- feat: Add database storage driver as alternative to Redis — stores metrics in 4 Eloquent-backed tables (`queue_metrics_keys`, `queue_metrics_hashes`, `queue_metrics_sets`, `queue_metrics_sorted_sets`)
- feat: Add 5 database repository implementations (`DatabaseWorkerRepository`, `DatabaseWorkerHeartbeatRepository`, `DatabaseJobMetricsRepository`, `DatabaseQueueMetricsRepository`, `DatabaseBaselineRepository`) mirroring Redis behavior
- feat: Add `DatabaseMetricsStore` providing the same API as `RedisMetricsStore` with Eloquent
- feat: Add `queue-metrics:cleanup-database` command for expired data removal and sorted set trimming
- feat: Driver-based repository resolution — set `QUEUE_METRICS_STORAGE=database` to auto-bind all database repositories; explicit overrides still take precedence
- feat: Add `max_samples_per_key` and `cleanup_chunk_size` config options
- perf: Bulk `incrementHashFields` method reduces lock contention (4 transactions → 1 per job completion)
- perf: Heartbeat throttling for database driver — skips writes if same state and <10s since last write (~90% reduction in heartbeat queries)
- fix: Handle `-inf`/`+inf` in sorted set score queries for database driver
- fix: Resolve all PHPStan errors in database driver (122 errors → 0)

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.4.0...v2.5.0

## v2.4.0 - Expose worker memory limit in metrics events - 2026-04-07

### What's Changed

- feat: Add `workerMemoryLimitMb` to `JobMetricsCompleted` and `JobMetricsFailed` events — enables downstream consumers to calculate memory utilization percentage (e.g. 256/512 MB = 50%)
- refactor: Extract duplicated `getWorkerMemoryLimitMb()` into shared `MemoryLimitParser` utility
- fix: Resolve PHPStan level 9 errors — `ini_get()` never returns `false` for known settings
- tests: Add comprehensive `MemoryLimitParser` tests (M/G/K/bytes/lowercase/unlimited)
- tests: Update event tests to cover `workerMemoryLimitMb` property
- docs: Document `workerMemoryLimitMb` in events reference

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.3.0...v2.4.0

## v2.3.0 - Add JobMetricsFailed event and fix ProcessMetrics leak - 2026-04-05

### What's Changed

- feat: Add `JobMetricsFailed` event with per-job metrics (duration, memory, CPU, exception) for downstream consumers like queue-monitor
- feat: Add `JobMetricsCompleted` event (existed but was never committed)
- fix: Stop ProcessMetrics tracker on job failure — `ProcessMetrics::start()` was called in `JobProcessingListener` but `ProcessMetrics::stop()` was only called on success, leaking trackers on failure
- fix: Resolve 17 pre-existing PHPStan errors from named args in `Dispatchable::dispatch()` calls
- docs: Document `JobMetricsCompleted` and `JobMetricsFailed` events

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.2.0...v2.3.0

## v2.2.0 - Add Laravel 13 support - 2026-04-05

### What's Changed

- feat: Add Laravel 13 support with orchestra/testbench ^11.0
- ci: Add Laravel 13 to test matrix (unit + Redis integration)
- docs: Update version references in README and documentation

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.1.1...v2.2.0

## v2.1.1 - Fix addToSet type error & CI hardening - 2026-04-04

### What's Changed

- fix: Wrap `$serverKey` in array for `PipelineWrapper::addToSet()` in `recordHostnameMetrics()` — caused `TypeError` in production
- fix: Resolve PHPStan level 9 errors (`new static` → `new self`, typed array extraction in `PrometheusService`)
- ci: Add `pull_request` triggers to PHPStan, Pint, and test workflows so they gate PRs
- ci: Limit `push` triggers to `main` branch to prevent duplicate CI runs
- ci: Add concurrency groups to cancel stale workflow runs

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.1.0...v2.1.1

## v2.1.0 - Fix type casting in artisan commands - 2026-04-04

### What's Changed

- fix: Cast CLI option and config values to int in `CleanupStaleWorkersCommand` — `$this->option()` returns `string|null`, but `cleanupStaleWorkers()` requires `int`
- fix: Extract depth integer from nested array in `RecordTrendDataCommand` — `getAllQueuesWithMetrics()` returns depth as `['total' => ..., 'pending' => ...]`, but `execute()` expects `int`
- tests: Add unit tests for both commands

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v2.0.0...v2.1.0

## v2.0.0 - Rebranded to Cbox & Quality of Life Improvements - 2026-01-20

### What's Changed

- chore(deps): bump dependabot/fetch-metadata from 2.4.0 to 2.5.0 by @dependabot[bot] in https://github.com/cboxdk/laravel-queue-metrics/pull/2

### New Contributors

- @dependabot[bot] made their first contribution in https://github.com/cboxdk/laravel-queue-metrics/pull/2

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/commits/v2.0.0

## v1.5.0 - 2026-01-09

### What's Changed

- fix: Cast job IDs to string in all listeners for database queue driver compatibility
  - Laravel's database queue driver returns int job IDs while Redis/SQS return strings
  - All listeners now cast `$job->getJobId()` to string for consistent handling
  - Repository interfaces accept `string|int` with internal string casting
  

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.4.0...v1.5.0

## v1.4.2 - 2026-01-08

### What's Changed

- fix: Cast job IDs to string in all listeners for consistency
  - Ensures consistent string type for job IDs throughout listener logic
  - Fixes potential type issues with database queue driver returning int IDs
  

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.4.1...v1.4.2

## v1.4.1 - 2026-01-08

### What's Changed

- fix: Accept both string and int job IDs from Laravel queue drivers
  - Laravel's database queue driver returns int job IDs while Redis/SQS drivers return string IDs
  - Changed `$jobId` parameter type from `string` to `string|int` in all actions and repository interfaces
  

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.4.0...v1.4.1

## v1.4.0 - 2026-01-02

### What's Changed

- feat: Add PHP 8.5 support
- Update all dependencies to latest versions

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.3.1...v1.4.0

## v1.3.1 - 2026-01-01

### What's Changed

- fix: Achieve PHPStan Level 9 compliance with empty baseline
  - Remove redundant type checks and operators
  - Add proper type annotations and validation guards
  - Fix Carbon timestamp casting for binary operations
  - Clear baseline from 32 errors to 0
  

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.3.0...v1.3.1

## v1.3.0 - 2025-11-20

### What's Changed

- refactor!: Restructure metrics response for clear abstraction separation by @sylvesterdamgaard in https://github.com/cboxdk/laravel-queue-metrics/pull/3

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.2.0...v1.3.0

## v1.2.0 - 2025-11-20

### What's Changed

- Fix race conditions and implement queue metrics aggregation by @sylvesterdamgaard in https://github.com/cboxdk/laravel-queue-metrics/pull/2

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v1.1.0...v1.2.0

## v1.1.0 - 2025-11-19

### What's Changed

- fix(redis): use spread operator for variadic Redis set operations by @sylvesterdamgaard in https://github.com/cboxdk/laravel-queue-metrics/pull/1

### New Contributors

- @sylvesterdamgaard made their first contribution in https://github.com/cboxdk/laravel-queue-metrics/pull/1

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/compare/v0.0.1...v1.1.0

## v1.0.0 - 2025-11-19

**Full Changelog**: https://github.com/cboxdk/laravel-queue-metrics/commits/v1.0.0
