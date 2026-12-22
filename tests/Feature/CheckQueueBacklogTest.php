<?php

use App\Jobs\RunHttpCheck;
use App\Models\Monitor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\artisan;

afterEach(function () {
    Carbon::setTestNow();
});

it('queues at most one pending check per monitor while workers are behind', function () {
    Queue::fake();
    Carbon::setTestNow('2026-07-18 12:00:00');
    $monitor = Monitor::factory()->create(['interval_seconds' => 60, 'next_check_at' => now()]);

    // Five scheduler ticks pass while no worker has picked the first job up.
    foreach (range(0, 4) as $minute) {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00')->addMinutes($minute));
        artisan('uptime:dispatch-checks');
    }

    Queue::assertPushed(RunHttpCheck::class, 1);
});

it('keeps checks for different monitors independent', function () {
    Queue::fake();
    $first = Monitor::factory()->create();
    $second = Monitor::factory()->create();

    RunHttpCheck::dispatch($first->id);
    RunHttpCheck::dispatch($second->id);
    RunHttpCheck::dispatch($first->id);

    Queue::assertPushed(RunHttpCheck::class, 2);
});

it('accepts the next check once the pending one has run', function () {
    // The sync connection runs each job inline, which releases its unique lock.
    Http::fake(['*' => Http::response('OK', 200)]);
    $monitor = Monitor::factory()->create();

    RunHttpCheck::dispatch($monitor->id);
    RunHttpCheck::dispatch($monitor->id);

    expect($monitor->checks()->count())->toBe(2);
});

it('gives the worker enough time for the slowest possible check', function () {
    $job = new RunHttpCheck(1);
    $worstCase = (1 + Monitor::MAX_REDIRECTS) * Monitor::MAX_TIMEOUT_SECONDS;

    expect($job->timeout)->toBeGreaterThan($worstCase);
    expect($job->timeout)->toBeLessThanOrEqual(RunHttpCheck::lockSeconds());
});

it('does not redeliver a check that is still running', function (string $connection) {
    // A job still running past retry_after is handed to another worker, so
    // every queue that redelivers on a timer must wait longer than the check
    // job's own timeout. Redis is optional, not excluded, so it counts too.
    expect(config("queue.connections.{$connection}.retry_after"))
        ->toBeGreaterThan((new RunHttpCheck(1))->timeout);
})->with(['database', 'redis', 'beanstalkd']);
