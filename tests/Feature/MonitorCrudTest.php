<?php

use App\Jobs\RunSslCheck;
use App\Models\Check;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\User;
use App\Support\CheckOutcome;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    actingAs(User::factory()->create());
});

function validMonitorPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Client A website',
        'url' => 'https://client-a.example',
        'interval_seconds' => 300,
        'timeout_seconds' => 10,
        'expected_status' => 200,
        'expected_keyword' => 'Welcome',
        'confirmation_threshold' => 2,
    ], $overrides);
}

it('requires authentication for monitor routes', function () {
    auth()->logout();

    get('/monitors')->assertRedirect('/login');
});

it('shows an empty state when there are no monitors', function () {
    get('/monitors')
        ->assertOk()
        ->assertSee('No monitors yet');
});

it('renders the create, show, and edit screens', function () {
    $monitor = Monitor::factory()->create([
        'url' => 'https://client-a.example',
        'ssl_expires_at' => now()->addDays(20),
    ]);
    Check::factory()->for($monitor)->create();

    get('/monitors/create')->assertOk()->assertSee('Add monitor');
    get("/monitors/{$monitor->id}")->assertOk()->assertSee($monitor->name)->assertSee('SSL expires');
    get("/monitors/{$monitor->id}/edit")->assertOk()->assertSee('Edit monitor');
});

it('associates monitor form hints and the group select with their inputs for assistive tech', function () {
    get('/monitors/create')
        ->assertOk()
        ->assertSee('<p class="hint" id="url-hint">', false)
        ->assertSee('aria-describedby="url-hint', false)
        // The group select previously carried no aria-describedby at all.
        ->assertSee('aria-describedby="monitor_group_id-hint', false)
        ->assertSee('aria-describedby="expected_keyword-hint', false)
        ->assertSee('aria-describedby="confirmation_threshold-hint', false);
});

it('creates a monitor and marks it due immediately as unknown', function () {
    post('/monitors', validMonitorPayload())->assertRedirect();

    $monitor = Monitor::first();
    expect($monitor)->not->toBeNull();
    expect($monitor->status)->toBe('unknown');
    expect($monitor->is_active)->toBeTrue();
    expect($monitor->next_check_at)->not->toBeNull();
});

it('rejects a non-http url scheme', function () {
    post('/monitors', validMonitorPayload(['url' => 'ftp://client-a.example']))
        ->assertSessionHasErrors('url');

    expect(Monitor::count())->toBe(0);
});

it('rejects an unsupported interval', function () {
    post('/monitors', validMonitorPayload(['interval_seconds' => 120]))
        ->assertSessionHasErrors('interval_seconds');

    expect(Monitor::count())->toBe(0);
});

it('rejects an out-of-range timeout and threshold', function () {
    post('/monitors', validMonitorPayload(['timeout_seconds' => 40]))
        ->assertSessionHasErrors('timeout_seconds');

    post('/monitors', validMonitorPayload(['confirmation_threshold' => 20]))
        ->assertSessionHasErrors('confirmation_threshold');

    expect(Monitor::count())->toBe(0);
});

it('accepts a 2048-char url but rejects a longer one', function () {
    $base = 'https://client-a.example/';
    $ok = $base.str_repeat('a', 2048 - strlen($base));
    $tooLong = $base.str_repeat('a', 2049 - strlen($base));

    post('/monitors', validMonitorPayload(['url' => $ok]))->assertRedirect();
    expect(Monitor::count())->toBe(1);

    post('/monitors', validMonitorPayload(['name' => 'Other', 'url' => $tooLong]))
        ->assertSessionHasErrors('url');
    expect(Monitor::count())->toBe(1);
});

it('nulls an empty keyword', function () {
    post('/monitors', validMonitorPayload(['expected_keyword' => '   ']))->assertRedirect();

    expect(Monitor::first()->expected_keyword)->toBeNull();
});

it('updates a monitor and can pause it', function () {
    $monitor = Monitor::factory()->create();

    put("/monitors/{$monitor->id}", validMonitorPayload([
        'name' => 'Renamed',
        'is_active' => '0',
    ]))->assertRedirect();

    $monitor->refresh();
    expect($monitor->name)->toBe('Renamed');
    expect($monitor->is_active)->toBeFalse();
});

it('deletes a monitor and cascades its checks and incidents', function () {
    $monitor = Monitor::factory()->create();
    Check::factory()->for($monitor)->create();
    Incident::factory()->for($monitor)->create();

    delete("/monitors/{$monitor->id}")->assertRedirect('/monitors');

    expect(Monitor::count())->toBe(0);
    expect(Check::count())->toBe(0);
    expect(Incident::count())->toBe(0);
});

it('checks the certificate of a new https monitor right away', function () {
    Queue::fake();

    post('/monitors', validMonitorPayload(['url' => 'https://client-a.example']))->assertRedirect();
    post('/monitors', validMonitorPayload(['url' => 'http://plain.example']))->assertRedirect();

    Queue::assertPushed(RunSslCheck::class, 1);
    Queue::assertPushed(RunSslCheck::class, fn (RunSslCheck $job) => $job->monitorId === Monitor::where('url', 'https://client-a.example')->value('id'));
});

it('clears the old host\'s certificate state and rechecks when the url changes', function () {
    Queue::fake();
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'url' => 'https://old.example',
        'next_check_at' => now()->addMinutes(5),
        'ssl_expires_at' => now()->addDays(5),
        'ssl_checked_at' => now()->subHour(),
        'ssl_notified_days' => 7,
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['url' => 'https://new.example', 'is_active' => '1']))
        ->assertRedirect();

    $monitor->refresh();
    expect($monitor->ssl_expires_at)->toBeNull();
    expect($monitor->ssl_checked_at)->toBeNull();
    expect($monitor->ssl_notified_days)->toBeNull();
    expect($monitor->next_check_at->equalTo(now()))->toBeTrue();
    Queue::assertPushed(RunSslCheck::class, fn (RunSslCheck $job) => $job->monitorId === $monitor->id);
});

it('lets the new host warn at every threshold after a url change', function () {
    Queue::fake();
    // The old certificate already warned at 7 days. The new host's certificate
    // expires in 10 days, which is not a renewal of the old one, so without the
    // reset its 14-day and 7-day warnings would both be swallowed.
    $monitor = Monitor::factory()->create([
        'url' => 'https://old.example',
        'ssl_expires_at' => now()->addDays(30),
        'ssl_notified_days' => 7,
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['url' => 'https://new.example', 'is_active' => '1']));

    expect($monitor->fresh()->applySslResult(now()->addDays(10)))->toBe(14);
});

it('keeps certificate state and schedule when the url is unchanged', function () {
    Queue::fake();
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'url' => 'https://client-a.example',
        'interval_seconds' => 300,
        'next_check_at' => now()->addMinutes(3),
        'ssl_expires_at' => now()->addDays(40),
        'ssl_notified_days' => 30,
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['name' => 'Renamed', 'is_active' => '1']))->assertRedirect();

    $monitor->refresh();
    expect($monitor->ssl_notified_days)->toBe(30);
    expect($monitor->ssl_expires_at)->not->toBeNull();
    expect($monitor->next_check_at->equalTo(now()->addMinutes(3)))->toBeTrue();
    Queue::assertNotPushed(RunSslCheck::class);
});

it('applies a shorter interval from the last check instead of the old schedule', function () {
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'interval_seconds' => 3600,
        'last_checked_at' => now()->subSeconds(30),
        'next_check_at' => now()->addSeconds(3570),
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload([
        'url' => $monitor->url,
        'interval_seconds' => 60,
        'is_active' => '1',
    ]))->assertRedirect();

    expect($monitor->fresh()->next_check_at->equalTo(now()->addSeconds(30)))->toBeTrue();
});

it('makes the monitor due now when the shorter interval has already elapsed', function () {
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'interval_seconds' => 3600,
        'last_checked_at' => now()->subMinutes(10),
        'next_check_at' => now()->addMinutes(50),
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload([
        'url' => $monitor->url,
        'interval_seconds' => 300,
        'is_active' => '1',
    ]))->assertRedirect();

    expect($monitor->fresh()->next_check_at->equalTo(now()))->toBeTrue();
});

it('applies a longer interval from the last check too', function () {
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'interval_seconds' => 60,
        'last_checked_at' => now()->subSeconds(20),
        'next_check_at' => now()->addSeconds(40),
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload([
        'url' => $monitor->url,
        'interval_seconds' => 900,
        'is_active' => '1',
    ]))->assertRedirect();

    expect($monitor->fresh()->next_check_at->equalTo(now()->addSeconds(880)))->toBeTrue();
});

it('starts a fresh failure streak when a paused monitor is resumed', function () {
    Queue::fake();
    $this->freezeSecond();
    $monitor = Monitor::factory()->create([
        'url' => 'https://client-a.example',
        'confirmation_threshold' => 2,
        'status' => 'up',
        'is_active' => false,
        'consecutive_failures' => 1,
        'first_failed_at' => now()->subDays(10),
        'last_error' => 'timeout',
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['is_active' => '1']))->assertRedirect();

    $monitor->refresh();
    expect($monitor->consecutive_failures)->toBe(0);
    expect($monitor->first_failed_at)->toBeNull();

    // One failure after resuming is the start of a new streak, not the end of the old one.
    $monitor->applyCheckResult(CheckOutcome::failure('timeout'));
    expect($monitor->status)->toBe('up');
    expect(Incident::count())->toBe(0);

    $monitor->applyCheckResult(CheckOutcome::failure('timeout'));
    expect($monitor->status)->toBe('down');
    expect(Incident::sole()->started_at->equalTo(now()))->toBeTrue();
});

it('starts a fresh streak when the monitor is pointed at a new url', function () {
    Queue::fake();
    $monitor = Monitor::factory()->create([
        'url' => 'https://old.example',
        'confirmation_threshold' => 2,
        'status' => 'up',
        'consecutive_failures' => 1,
        'first_failed_at' => now()->subMinutes(5),
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['url' => 'https://new.example', 'is_active' => '1']))
        ->assertRedirect();

    $monitor->refresh();
    expect($monitor->consecutive_failures)->toBe(0);
    expect($monitor->first_failed_at)->toBeNull();
});

it('keeps the streak when an active monitor is edited without a new url', function () {
    $monitor = Monitor::factory()->create([
        'url' => 'https://client-a.example',
        'confirmation_threshold' => 2,
        'consecutive_failures' => 1,
        'first_failed_at' => now()->subMinutes(5),
    ]);

    put("/monitors/{$monitor->id}", validMonitorPayload(['name' => 'Renamed', 'is_active' => '1']))->assertRedirect();

    expect($monitor->fresh()->consecutive_failures)->toBe(1);
});

it('says never for a monitor that has not been checked yet', function () {
    $fresh = Monitor::factory()->create(['last_checked_at' => null]);
    $checked = Monitor::factory()->create(['last_checked_at' => '2026-07-18 09:41:00']);

    get("/monitors/{$fresh->id}")->assertOk()->assertSeeInOrder(['Last checked', 'Never']);
    get("/monitors/{$checked->id}")->assertOk()->assertSee('2026-07-18 09:41:00 UTC');
});
