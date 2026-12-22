<?php

use App\Jobs\RunHttpCheck;
use App\Jobs\RunSslCheck;
use App\Jobs\SendAlert;
use App\Models\AlertChannel;
use App\Models\Monitor;
use App\Support\Ssl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// A check reads the monitor, then spends up to minutes on the network. These
// tests change the monitor while the request is "in flight" (from inside the
// faked response) and assert the finished result is judged against the row as
// it is now, not the copy the check started from.

beforeEach(function () {
    Queue::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** An up monitor one failure away from going down, with an enabled channel. */
function monitorAboutToGoDown(array $attributes = []): Monitor
{
    $monitor = Monitor::factory()->up()->create(array_merge([
        'confirmation_threshold' => 1,
        'url' => 'https://client-a.example',
    ], $attributes));
    $monitor->channels()->attach(AlertChannel::factory()->create()->id);

    return $monitor;
}

/** Fake a failing target that runs $meanwhile while the request is open. */
function failWhileInFlight(Closure $meanwhile): void
{
    Http::fake(function () use ($meanwhile) {
        $meanwhile();

        return Http::response('down', 503);
    });
}

it('discards a failing check when the monitor is paused while it runs', function () {
    $monitor = monitorAboutToGoDown();
    failWhileInFlight(fn () => Monitor::whereKey($monitor->id)->update(['is_active' => false]));

    (new RunHttpCheck($monitor->id))->handle();

    $monitor->refresh();
    expect($monitor->is_active)->toBeFalse();
    expect($monitor->status)->toBe('up');
    expect($monitor->consecutive_failures)->toBe(0);
    expect($monitor->checks()->count())->toBe(0);
    expect($monitor->incidents()->count())->toBe(0);
    Queue::assertNotPushed(SendAlert::class);
});

it('discards a recovering check when the monitor is paused while it runs', function () {
    $monitor = Monitor::factory()->down()->create(['confirmation_threshold' => 1]);
    $monitor->channels()->attach(AlertChannel::factory()->create()->id);
    $incident = $monitor->incidents()->create(['started_at' => now()->subHour()]);
    Http::fake(function () use ($monitor) {
        Monitor::whereKey($monitor->id)->update(['is_active' => false]);

        return Http::response('ok', 200);
    });

    (new RunHttpCheck($monitor->id))->handle();

    expect($monitor->fresh()->status)->toBe('down');
    expect($incident->fresh()->closed_at)->toBeNull();
    Queue::assertNotPushed(SendAlert::class);
});

it('discards a check when the monitor is deleted while it runs', function () {
    $monitor = monitorAboutToGoDown();
    failWhileInFlight(fn () => Monitor::whereKey($monitor->id)->delete());

    (new RunHttpCheck($monitor->id))->handle();

    expect(Monitor::find($monitor->id))->toBeNull();
    Queue::assertNotPushed(SendAlert::class);
});

it('discards a check of the old URL when the monitor is re-pointed while it runs', function () {
    $monitor = monitorAboutToGoDown();
    failWhileInFlight(fn () => Monitor::whereKey($monitor->id)->update(['url' => 'https://client-b.example']));

    (new RunHttpCheck($monitor->id))->handle();

    $monitor->refresh();
    expect($monitor->status)->toBe('up');
    expect($monitor->checks()->count())->toBe(0);
    expect($monitor->incidents()->count())->toBe(0);
    Queue::assertNotPushed(SendAlert::class);
});

it('discards a verdict made against expectations edited while the check ran', function () {
    // The target answers 503 and the operator, seeing that is now expected,
    // changes the expected status mid-check. The result was judged against the
    // old 200 and must not count as a failure, let alone open an incident.
    $monitor = monitorAboutToGoDown(['expected_status' => 200]);
    failWhileInFlight(fn () => Monitor::whereKey($monitor->id)->update(['expected_status' => 503]));

    (new RunHttpCheck($monitor->id))->handle();

    $monitor->refresh();
    expect($monitor->status)->toBe('up');
    expect($monitor->consecutive_failures)->toBe(0);
    expect($monitor->checks()->count())->toBe(0);
    expect($monitor->incidents()->count())->toBe(0);
    Queue::assertNotPushed(SendAlert::class);
});

it('discards a verdict made against a keyword edited while the check ran', function () {
    $monitor = monitorAboutToGoDown(['expected_keyword' => 'Welcome']);
    Http::fake(function () use ($monitor) {
        Monitor::whereKey($monitor->id)->update(['expected_keyword' => 'Maintenance']);

        return Http::response('Maintenance until 10:00', 200);
    });

    (new RunHttpCheck($monitor->id))->handle();

    expect($monitor->fresh()->checks()->count())->toBe(0);
    expect($monitor->incidents()->count())->toBe(0);
    Queue::assertNotPushed(SendAlert::class);
});

it('applies the result to settings edited while the check ran', function () {
    // Raising the confirmation threshold mid-check must count: one failure is
    // no longer enough to open an incident.
    $monitor = monitorAboutToGoDown();
    failWhileInFlight(fn () => Monitor::whereKey($monitor->id)->update(['confirmation_threshold' => 3]));

    (new RunHttpCheck($monitor->id))->handle();

    $monitor->refresh();
    expect($monitor->status)->toBe('up');
    expect($monitor->consecutive_failures)->toBe(1);
    expect($monitor->checks()->sole()->ok)->toBeFalse();
    expect($monitor->incidents()->count())->toBe(0);
    Queue::assertNotPushed(SendAlert::class);
});

it('still opens an incident and alerts when nothing changed mid-check', function () {
    $monitor = monitorAboutToGoDown();
    failWhileInFlight(fn () => null);

    (new RunHttpCheck($monitor->id))->handle();

    expect($monitor->fresh()->status)->toBe('down');
    expect($monitor->incidents()->whereNull('closed_at')->count())->toBe(1);
    Queue::assertPushed(SendAlert::class, 1);
});

/** Fake a certificate read that runs $meanwhile before it returns. */
function sslReadWhile(CarbonImmutable $expiresAt, Closure $meanwhile): void
{
    app()->instance(Ssl::class, new class($expiresAt, $meanwhile) extends Ssl
    {
        public function __construct(private CarbonImmutable $date, private Closure $meanwhile) {}

        public function expiresAt(string $url): ?CarbonImmutable
        {
            ($this->meanwhile)();

            return $this->date;
        }
    });
}

it('discards an SSL result and its warning when the monitor is paused during the read', function () {
    Carbon::setTestNow('2026-07-18 00:00:00');
    $monitor = monitorAboutToGoDown();
    sslReadWhile(CarbonImmutable::now()->addDays(5), fn () => Monitor::whereKey($monitor->id)->update(['is_active' => false]));

    (new RunSslCheck($monitor->id))->handle(app(Ssl::class));

    $monitor->refresh();
    expect($monitor->ssl_expires_at)->toBeNull();
    expect($monitor->ssl_notified_days)->toBeNull();
    Queue::assertNotPushed(SendAlert::class);
});

it('discards an SSL result read from the old host when the monitor is re-pointed', function () {
    Carbon::setTestNow('2026-07-18 00:00:00');
    $monitor = monitorAboutToGoDown();
    sslReadWhile(CarbonImmutable::now()->addDays(5), fn () => Monitor::whereKey($monitor->id)->update(['url' => 'https://client-b.example']));

    (new RunSslCheck($monitor->id))->handle(app(Ssl::class));

    expect($monitor->fresh()->ssl_expires_at)->toBeNull();
    Queue::assertNotPushed(SendAlert::class);
});
