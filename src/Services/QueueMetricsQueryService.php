<?php

declare(strict_types=1);

namespace Cbox\LaravelQueueMetrics\Services;

use Cbox\LaravelQueueMetrics\Contracts\QueueInspector;
use Cbox\LaravelQueueMetrics\DataTransferObjects\BaselineData;
use Cbox\LaravelQueueMetrics\DataTransferObjects\QueueDepthData;
use Cbox\LaravelQueueMetrics\DataTransferObjects\QueueMetricsData;
use Cbox\LaravelQueueMetrics\Repositories\Contracts\BaselineRepository;
use Cbox\LaravelQueueMetrics\Repositories\Contracts\QueueMetricsRepository;
use Cbox\LaravelQueueMetrics\Repositories\Contracts\WorkerHeartbeatRepository;
use Cbox\LaravelQueueMetrics\Support\KeySegment;
use Cbox\LaravelQueueMetrics\Support\RedisMetricsStore;

/**
 * Service for querying queue-specific metrics.
 */
final readonly class QueueMetricsQueryService
{
    public function __construct(
        private QueueMetricsRepository $queueMetricsRepository,
        private BaselineRepository $baselineRepository,
        private QueueInspector $queueInspector,
        private RedisMetricsStore $redisStore,
        private RedisKeyScannerService $keyScanner,
        private WorkerHeartbeatRepository $workerHeartbeatRepository,
        private TrendAnalysisService $trendAnalysis,
    ) {}

    /**
     * Get comprehensive metrics for a specific queue.
     */
    public function getQueueMetrics(
        string $connection = 'default',
        string $queue = 'default',
    ): QueueMetricsData {
        return $this->composeQueueMetrics(
            $connection,
            $queue,
            $this->queueMetricsRepository->getQueueState($connection, $queue),
        );
    }

    /**
     * @param  array{depth: int, pending: int, scheduled: int, reserved: int, delayed_due_now: int, oldest_job_age: int}  $state
     */
    private function composeQueueMetrics(
        string $connection,
        string $queue,
        array $state,
    ): QueueMetricsData {
        $metrics = $this->queueMetricsRepository->getLatestMetrics($connection, $queue);
        $health = $this->queueMetricsRepository->getHealthStatus($connection, $queue);

        // Live state wins over the recorded snapshot for state-shaped fields:
        // a snapshot is always staler than the queue read made moments ago,
        // and a snapshot missing those fields must never mask them as zero.
        return QueueMetricsData::fromArray(array_merge($metrics, $state, [
            'connection' => $connection,
            'queue' => $queue,
            'health' => $health,
        ]));
    }

    /**
     * Get queue depth (pending, reserved, delayed jobs).
     */
    public function getQueueDepth(
        string $connection = 'default',
        string $queue = 'default',
    ): QueueDepthData {
        return $this->queueInspector->getQueueDepth($connection, $queue);
    }

    /**
     * Get baseline metrics for a queue.
     */
    public function getBaseline(
        string $connection,
        string $queue,
    ): ?BaselineData {
        return $this->baselineRepository->getBaseline($connection, $queue);
    }

    /**
     * Get trend data for a queue.
     *
     * @return array<string, mixed>
     */
    public function getQueueTrends(
        string $connection,
        string $queue,
        int $periodSeconds = 3600,
    ): array {
        return [
            'depth' => $this->trendAnalysis->analyzeQueueDepthTrend($connection, $queue, $periodSeconds),
            'throughput' => $this->trendAnalysis->analyzeThroughputTrend($connection, $queue, $periodSeconds),
        ];
    }

    /**
     * Get all queue names across all connections.
     *
     * @return array<string>
     */
    public function getAllQueues(): array
    {
        return $this->queueInspector->getAllQueues();
    }

    /**
     * Get all queues with full metrics including depth, utilization, etc.
     * Discovers ALL queues by scanning both job metrics AND queued job keys.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAllQueuesWithMetrics(): array
    {
        $queues = [];

        // Pattern 1: Completed jobs - queue_metrics:jobs:connection:queue:JobClass
        $jobsPattern = $this->redisStore->key('jobs', '*', '*', '*');

        // Pattern 2: Queued jobs - queue_metrics:queued:connection:queue:JobClass
        $queuedPattern = $this->redisStore->key('queued', '*', '*', '*');

        // Parse keys to extract connection:queue combinations
        $keyParser = function (string $keyWithoutPrefix): ?array {
            // Parse: {jobs|queued}:connection:queue:JobClass
            $parts = explode(':', $keyWithoutPrefix);
            if (count($parts) < 4) {
                return null;
            }

            // parts[0] = jobs|queued
            // parts[1] = connection
            // parts[2] = queue
            return [
                'connection' => KeySegment::unescape($parts[1]),
                'queue' => KeySegment::unescape($parts[2]),
            ];
        };

        $discoveredQueues = $this->keyScanner->scanAndParseKeys($jobsPattern, $queuedPattern, $keyParser);

        // Raw keys expire after the `raw` TTL even while jobs still wait, so
        // also include every queue in the discovery index (`aggregated` TTL).
        foreach ($this->queueMetricsRepository->listQueues() as $known) {
            $discoveredQueues["{$known['connection']}:{$known['queue']}"] ??= $known;
        }

        // Build comprehensive metrics for each discovered queue
        foreach ($discoveredQueues as $queueKey => $queueData) {
            $connection = $queueData['connection'];
            $queue = $queueData['queue'];

            try {
                $depth = $this->getQueueDepth($connection, $queue);
                // Reuse the depth just measured instead of a second full
                // inspector read through the repository's getQueueState().
                $metrics = $this->composeQueueMetrics($connection, $queue, $depth->toQueueStateArray());
                $baseline = $this->getBaseline($connection, $queue);

                // Get workers for this specific queue
                $workers = $this->workerHeartbeatRepository
                    ->getActiveWorkers($connection, $queue);

                $activeWorkers = $workers->count();

                // Calculate worker utilization from busy/idle time
                $totalBusyTime = 0;
                $totalIdleTime = 0;
                foreach ($workers as $worker) {
                    $totalBusyTime += $worker->busyTimeSeconds;
                    $totalIdleTime += $worker->idleTimeSeconds;
                }

                $totalTime = $totalBusyTime + $totalIdleTime;
                $lifetimeBusyPercent = $totalTime > 0 ? ($totalBusyTime / $totalTime) * 100 : 0;

                // Calculate current worker state (% busy right now)
                $busyWorkers = $workers->filter(fn ($w) => $w->state->value === 'busy')->count();
                $currentBusyPercent = $activeWorkers > 0 ? ($busyWorkers / $activeWorkers) * 100 : 0;

                // Get trend data
                $trends = $this->getQueueTrends($connection, $queue);

                $queues[$queueKey] = [
                    'connection' => $connection,
                    'queue' => $queue,
                    'driver' => $connection,
                    // Instantaneous queue state (current snapshot)
                    'depth' => [
                        'total' => $depth->totalJobs(),
                        'pending' => $depth->pendingJobs,
                        'scheduled' => $depth->delayedJobs,
                        'reserved' => $depth->reservedJobs,
                        'delayed_due_now' => $depth->delayedDueNowJobs,
                        'oldest_job_age_seconds' => $depth->secondsOldestPendingJob() ?? 0,
                        'oldest_job_age_status' => $depth->oldestPendingJobAge?->toIso8601String() ?? 'unknown',
                    ],
                    // Windowed performance metrics (60-second window from CalculateQueueMetricsAction)
                    'performance_60s' => [
                        'throughput_per_minute' => $metrics->throughputPerMinute,
                        'avg_duration_ms' => $metrics->avgDuration,
                        'window_seconds' => 60,
                    ],
                    // Lifetime metrics (since first job)
                    'lifetime' => [
                        'failure_rate_percent' => $metrics->failureRate,
                    ],
                    // Worker metrics for this queue
                    'workers' => [
                        'active_count' => $activeWorkers,
                        'current_busy_percent' => round($currentBusyPercent, 2),
                        'lifetime_busy_percent' => round($lifetimeBusyPercent, 2),
                    ],
                    'baseline' => $baseline ? $baseline->toArray() : null,
                    'trends' => $trends,
                    'timestamp' => now()->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                // Log the exception for debugging
                logger()->error('Failed to get queue metrics', [
                    'connection' => $connection,
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);

                // Skip queues that can't be retrieved
                continue;
            }
        }

        return $queues;
    }

    /**
     * Health check for queue metrics system.
     *
     * @return array{status: string, timestamp: int}
     */
    public function healthCheck(): array
    {
        return [
            'status' => 'healthy',
            'timestamp' => time(),
        ];
    }
}
