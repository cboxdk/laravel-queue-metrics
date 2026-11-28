<?php

declare(strict_types=1);

use Carbon\Carbon;
use Cbox\LaravelQueueMetrics\Listeners\JobQueuedListener;
use Cbox\LaravelQueueMetrics\Repositories\Contracts\JobMetricsRepository;
use Cbox\LaravelQueueMetrics\Repositories\Contracts\QueueMetricsRepository;
use Illuminate\Queue\Events\JobQueued;
use Mockery\MockInterface;

beforeEach(function () {
    config(['queue-metrics.persistence.enabled' => true]);

    $this->repository = Mockery::mock(JobMetricsRepository::class);
    $this->queues = Mockery::mock(QueueMetricsRepository::class);
    $this->queues->shouldReceive('markQueueDiscovered')->byDefault();
    $this->listener = new JobQueuedListener($this->repository, $this->queues);
});

function queuedEventFor(?string $eventQueue, ?string $jobQueue): JobQueued
{
    $job = new stdClass;
    $job->queue = $jobQueue;

    $event = Mockery::mock(JobQueued::class);
    $event->connectionName = 'redis';
    $event->queue = $eventQueue;
    $event->job = $job;

    return $event;
}

function expectRecordedQueue(MockInterface $repository, string $expectedQueue): void
{
    $repository->shouldReceive('recordQueuedAt')->once()->withArgs(
        function (string $jobClass, string $connection, string $queue, Carbon $queuedAt) use ($expectedQueue): bool {
            return $queue === $expectedQueue && $connection === 'redis';
        }
    );
}

it('records the queue carried by the event when the job instance has none', function () {
    expectRecordedQueue($this->repository, 'reports');

    $this->listener->handle(queuedEventFor(eventQueue: 'reports', jobQueue: null));
});

it('falls back to the job instance queue when the event carries none', function () {
    expectRecordedQueue($this->repository, 'emails');

    $this->listener->handle(queuedEventFor(eventQueue: null, jobQueue: 'emails'));
});

it('prefers the event queue over the job instance queue', function () {
    expectRecordedQueue($this->repository, 'resolved');

    $this->listener->handle(queuedEventFor(eventQueue: 'resolved', jobQueue: 'stale'));
});

it('resolves the connection default queue for jobs dispatched without an explicit queue', function () {
    config(['queue.connections.redis.queue' => 'myapp-jobs']);

    expectRecordedQueue($this->repository, 'myapp-jobs');

    $this->listener->handle(queuedEventFor(eventQueue: null, jobQueue: null));
});

it('falls back to default when neither the event, the job, nor the connection config carries a queue', function () {
    config(['queue.connections.redis.queue' => null]);

    expectRecordedQueue($this->repository, 'default');

    $this->listener->handle(queuedEventFor(eventQueue: null, jobQueue: null));
});

it('records the queue name when the queue is given as an SQS queue URL', function () {
    config(['queue.connections.redis.queue' => 'https://sqs.us-east-1.amazonaws.com/123456789012/emails']);

    expectRecordedQueue($this->repository, 'emails');

    $this->listener->handle(queuedEventFor(eventQueue: null, jobQueue: null));
});
