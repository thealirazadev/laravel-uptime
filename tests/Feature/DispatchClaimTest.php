<?php

use App\Console\Commands\DispatchDueChecks;
use App\Jobs\RunHttpCheck;
use App\Models\Monitor;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Queue::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('dispatches a check for each due monitor', function () {
    Monitor::factory()->due()->count(3)->create();

    artisan('uptime:dispatch-checks')->assertExitCode(0);

    Queue::assertPushed(RunHttpCheck::class, 3);
});

it('advances next_check_at by the interval when claiming', function () {
    $monitor = Monitor::factory()->due()->create(['interval_seconds' => 300]);

    artisan('uptime:dispatch-checks');

    $monitor->refresh();
    expect($monitor->next_check_at->isFuture())->toBeTrue();
    expect($monitor->next_check_at->gt(now()->addSeconds(200)))->toBeTrue();
});

it('does not re-dispatch a claimed monitor on a second immediate tick', function () {
    Monitor::factory()->due()->create();

    artisan('uptime:dispatch-checks');
    artisan('uptime:dispatch-checks');

    // The claim advanced next_check_at past now, so the second tick sees nothing.
    Queue::assertPushed(RunHttpCheck::class, 1);
});

it('skips paused monitors', function () {
    Monitor::factory()->due()->paused()->create();

    artisan('uptime:dispatch-checks');

    Queue::assertNotPushed(RunHttpCheck::class);
});

it('skips monitors that are not yet due', function () {
    Monitor::factory()->create(['next_check_at' => now()->addMinutes(5)]);

    artisan('uptime:dispatch-checks');

    Queue::assertNotPushed(RunHttpCheck::class);
});

it('claims a row only once even across two passes on the same due set', function () {
    $monitor = Monitor::factory()->due()->create();

    // Simulate two racing ticks by capturing the same boundary the command uses.
    $now = now();
    $first = Monitor::query()->whereKey($monitor->id)->where('next_check_at', '<=', $now)
        ->update(['next_check_at' => $now->copy()->addSeconds($monitor->interval_seconds)]);
    $second = Monitor::query()->whereKey($monitor->id)->where('next_check_at', '<=', $now)
        ->update(['next_check_at' => $now->copy()->addSeconds($monitor->interval_seconds)]);

    expect($first)->toBe(1);
    expect($second)->toBe(0);
});

it('keeps a steady cadence when the scheduler tick starts late', function () {
    Carbon::setTestNow('2026-07-18 12:00:00');
    $monitor = Monitor::factory()->create([
        'interval_seconds' => 60,
        'next_check_at' => now(),
    ]);

    // The tick that claims the 12:00 slot runs over a second late...
    Carbon::setTestNow('2026-07-18 12:00:01.400');
    artisan('uptime:dispatch-checks');

    // ...yet the next slot stays on the monitor's own minute grid.
    expect($monitor->fresh()->next_check_at->format('H:i:s'))->toBe('12:01:00');

    // The 12:00 check runs before the next tick, which frees the monitor's
    // pending-check slot just as a worker finishing the job would.
    (new UniqueLock(app(Cache::class)))->release(new RunHttpCheck($monitor->id));

    // So the next tick, which this time starts promptly, still finds it due.
    Carbon::setTestNow('2026-07-18 12:01:00.200');
    artisan('uptime:dispatch-checks');

    Queue::assertPushed(RunHttpCheck::class, 2);
    expect($monitor->fresh()->next_check_at->format('H:i:s'))->toBe('12:02:00');
});

it('skips missed slots after an outage instead of replaying them', function () {
    Carbon::setTestNow('2026-07-18 12:00:30');
    $monitor = Monitor::factory()->create([
        'interval_seconds' => 300,
        // Last scheduled slot was three hours ago: the scheduler was down.
        'next_check_at' => Carbon::parse('2026-07-18 09:00:00'),
    ]);

    artisan('uptime:dispatch-checks');
    artisan('uptime:dispatch-checks');

    // One check now, then the next slot on the original five-minute grid.
    Queue::assertPushed(RunHttpCheck::class, 1);
    expect($monitor->fresh()->next_check_at->format('H:i:s'))->toBe('12:05:00');
});

it('computes the next slot strictly after now on the interval grid', function (string $previous, string $now, int $interval, string $expected) {
    $next = DispatchDueChecks::nextSlot(Carbon::parse($previous), $interval, Carbon::parse($now));

    expect($next->format('Y-m-d H:i:s'))->toBe($expected);
})->with([
    'tick on the slot' => ['2026-07-18 12:00:00', '2026-07-18 12:00:00', 60, '2026-07-18 12:01:00'],
    'tick late in the slot' => ['2026-07-18 12:00:00', '2026-07-18 12:00:59.900', 60, '2026-07-18 12:01:00'],
    'tick exactly one interval late' => ['2026-07-18 12:00:00', '2026-07-18 12:01:00', 60, '2026-07-18 12:02:00'],
    'several intervals missed' => ['2026-07-18 12:00:00', '2026-07-18 12:17:10', 300, '2026-07-18 12:20:00'],
    'hourly monitor' => ['2026-07-18 12:00:07', '2026-07-18 12:00:08', 3600, '2026-07-18 13:00:07'],
]);
