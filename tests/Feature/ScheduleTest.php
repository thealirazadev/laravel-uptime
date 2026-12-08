<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

use function Pest\Laravel\travel;

function scheduledEvent(string $command): Event
{
    return collect(app(Schedule::class)->events())
        ->sole(fn (Event $event) => str_contains((string) $event->command, $command));
}

it('runs check dispatch again within minutes after a tick died holding its overlap lock', function () {
    $event = scheduledEvent('uptime:dispatch-checks');

    // A tick killed mid-run (deploy, out of memory) never releases its
    // overlap mutex; every later tick skips while the mutex lives.
    expect($event->mutex->create($event))->toBeTrue()
        ->and($event->shouldSkipDueToOverlapping())->toBeTrue();

    travel(10)->minutes();

    // Checks must not stay stopped for the scheduler's default 24 hours.
    expect($event->shouldSkipDueToOverlapping())->toBeFalse();
});
