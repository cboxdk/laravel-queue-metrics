<?php

declare(strict_types=1);

use Cbox\LaravelQueueMetrics\Listeners\JobQueuedListener;
use Cbox\LaravelQueueMetrics\Services\QueueMetricsQueryService;
use Cbox\LaravelQueueMetrics\Support\RedisMetricsStore;
use Cbox\LaravelQueueMetrics\Tests\Feature\Support\TestJob;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

/**
 * A queue whose jobs are dispatched but never processed must stay visible after
 * the raw `queued` keys expire: that is exactly when a backlog alert needs it.
 */
beforeEach(function () {
    if (! getenv('REDIS_AVAILABLE')) {
        $this->markTestSkipped('Requires Redis - run with redis group');
    }

    config()->set('queue-metrics.enabled', true);
    config()->set('queue-metrics.storage.driver', 'redis');
    config()->set('queue-metrics.storage.connection', 'default');
    config()->set('queue.default', 'redis');
    config()->set('queue.connections.redis', [
        'driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90,
    ]);

    Redis::connection('default')->flushdb();
    // The base TestCase boots with the package disabled, so wire the real listener.
    Event::listen(JobQueued::class, JobQueuedListener::class);
});

it('keeps a still-pending queue discoverable after its raw queued keys expire', function () {
    TestJob::dispatch()->onConnection('redis')->onQueue('backlog');
    TestJob::dispatch()->onConnection('redis')->onQueue('drained');
    // The drained queue's job is consumed; only `backlog` still waits.
    // Pop through the connection: cluster key names are hash-tagged.
    app('queue')->connection('redis')->pop('drained')?->delete();

    $service = app(QueueMetricsQueryService::class);
    expect(array_keys($service->getAllQueuesWithMetrics()))->toContain('redis:backlog');

    // Simulate the raw TTL passing: every raw `queued` key disappears.
    $store = app(RedisMetricsStore::class);
    foreach ($store->scanKeys($store->key('queued', '*', '*', '*')) as $key) {
        $store->driver()->delete($key);
    }

    $queues = $service->getAllQueuesWithMetrics();
    expect($queues)->toHaveKey('redis:backlog')
        ->and($queues['redis:backlog']['depth']['pending'])->toBe(1)
        // Discovery keeps a drained queue too; it reports zero, never a missing series.
        ->and($queues['redis:drained']['depth']['pending'] ?? null)->toBe(0);
})->group('redis');
