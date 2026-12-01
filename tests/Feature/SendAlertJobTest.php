<?php

use App\Jobs\SendAlert;
use App\Models\AlertChannel;
use App\Models\Incident;
use App\Models\Monitor;
use App\Support\Alerts\AlertPayload;
use Illuminate\Support\Facades\Http;

it('delivers via the webhook sender and records an alert_sent event', function () {
    Http::fake();

    $channel = AlertChannel::factory()->create([
        'type' => 'webhook',
        'name' => 'Ops hook',
        'config' => ['url' => 'https://hook.example/x'],
    ]);
    $monitor = Monitor::factory()->create();
    $incident = Incident::factory()->for($monitor)->create();

    (new SendAlert($channel->id, AlertPayload::incidentOpened($monitor, $incident), $incident->id))->handle();

    Http::assertSentCount(1);
    expect($incident->events()->where('type', 'alert_sent')->count())->toBe(1);
    expect($incident->events()->where('message', 'Alert sent via Webhook (Ops hook).')->exists())->toBeTrue();
});

it('skips a disabled channel without sending', function () {
    Http::fake();

    $channel = AlertChannel::factory()->disabled()->create([
        'type' => 'webhook',
        'config' => ['url' => 'https://hook.example/x'],
    ]);
    $monitor = Monitor::factory()->create();
    $incident = Incident::factory()->for($monitor)->create();

    (new SendAlert($channel->id, AlertPayload::incidentOpened($monitor, $incident), $incident->id))->handle();

    Http::assertNothingSent();
    expect($incident->events()->count())->toBe(0);
});

it('throws a sanitized exception so the queue retries without leaking the url', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $channel = AlertChannel::factory()->create([
        'type' => 'webhook',
        'config' => ['url' => 'https://secret-hook.example/x', 'secret' => 'topsecret'],
    ]);
    $monitor = Monitor::factory()->create();
    $incident = Incident::factory()->for($monitor)->create();

    try {
        (new SendAlert($channel->id, AlertPayload::incidentOpened($monitor, $incident), $incident->id))->handle();
        $this->fail('Expected the job to throw.');
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf(RuntimeException::class);
        expect($e->getMessage())->not->toContain('secret-hook.example');
        expect($e->getMessage())->not->toContain('topsecret');
        expect($e->getMessage())->toContain('HTTP 500');
    }
});

it('records alert_failed on the final failure', function () {
    $channel = AlertChannel::factory()->create(['type' => 'webhook', 'name' => 'Ops hook']);
    $monitor = Monitor::factory()->create();
    $incident = Incident::factory()->for($monitor)->create();

    (new SendAlert($channel->id, AlertPayload::incidentOpened($monitor, $incident), $incident->id))
        ->failed(new RuntimeException('boom'));

    expect($incident->events()->where('type', 'alert_failed')->count())->toBe(1);
    expect($incident->events()->where('message', 'Alert failed via Webhook (Ops hook).')->exists())->toBeTrue();
});

it('has three tries with escalating backoff', function () {
    $job = new SendAlert(1, AlertPayload::test());

    expect($job->tries)->toBe(3);
    expect($job->backoff)->toBe([60, 300]);
});

function incidentAlert(AlertChannel $channel): array
{
    $monitor = Monitor::factory()->create();
    $incident = Incident::factory()->for($monitor)->create();

    return [new SendAlert($channel->id, AlertPayload::incidentOpened($monitor, $incident), $incident->id), $incident];
}

it('fails immediately without retrying when the receiver rejects the request', function (int $status) {
    Http::fake(['*' => Http::response('no_service', $status)]);
    $channel = AlertChannel::factory()->create(['type' => 'slack', 'config' => ['webhook_url' => 'https://hooks.slack.example/T/B/x']]);
    [$job] = incidentAlert($channel);
    $job->withFakeQueueInteractions();

    $job->handle();

    $job->assertFailedWith(RuntimeException::class);
    $job->assertNotReleased();
})->with([400, 401, 403, 404, 410, 422]);

it('records alert_failed after a single attempt for a permanent rejection', function () {
    Http::fake(['*' => Http::response('', 404)]);
    $channel = AlertChannel::factory()->create([
        'type' => 'webhook',
        'name' => 'Ops hook',
        'config' => ['url' => 'https://hook.example/gone'],
    ]);
    [$job, $incident] = incidentAlert($channel);

    // The sync queue runs the job through the real worker path, so fail()
    // invokes failed() exactly as a queue worker would.
    dispatch($job);

    Http::assertSentCount(1);
    expect($incident->events()->where('type', 'alert_failed')->count())->toBe(1);
    expect($incident->events()->where('type', 'alert_sent')->count())->toBe(0);
});

it('keeps retrying transient failures through the normal backoff', function (int $status) {
    Http::fake(['*' => Http::response('', $status)]);
    $channel = AlertChannel::factory()->create(['type' => 'webhook', 'config' => ['url' => 'https://hook.example/x']]);
    [$job] = incidentAlert($channel);
    $job->withFakeQueueInteractions();

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, "HTTP {$status}");
    $job->assertNotFailed();
})->with([408, 500, 502, 503]);

it('waits for the receiver\'s retry-after on a 429', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '120'])]);
    $channel = AlertChannel::factory()->create(['type' => 'webhook', 'config' => ['url' => 'https://hook.example/x']]);
    [$job] = incidentAlert($channel);
    $job->withFakeQueueInteractions();

    $job->handle();

    $job->assertReleased(delay: 120);
    $job->assertNotFailed();
});

it('throws on a 429 during the last attempt so the failure is recorded', function () {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => '120'])]);
    $channel = AlertChannel::factory()->create(['type' => 'webhook', 'config' => ['url' => 'https://hook.example/x']]);
    [$job] = incidentAlert($channel);
    $job->withFakeQueueInteractions();
    $job->job->attempts = 3;

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'HTTP 429');
    $job->assertNotReleased();
});

it('parses and clamps retry-after values', function (?string $header, int $expected) {
    $job = (new SendAlert(1, AlertPayload::test()))->withFakeQueueInteractions();

    expect($job->retryDelay($header))->toBe($expected);
})->with([
    'delta seconds' => ['30', 30],
    'zero is at least one second' => ['0', 1],
    'clamped to one hour' => ['86400', SendAlert::MAX_RETRY_AFTER_SECONDS],
    'missing falls back to backoff' => [null, 60],
    'garbage falls back to backoff' => ['soon', 60],
]);

it('accepts retry-after as an http date', function () {
    $this->freezeTime();
    $job = (new SendAlert(1, AlertPayload::test()))->withFakeQueueInteractions();

    expect($job->retryDelay(now()->addSeconds(90)->toRfc7231String()))->toBe(90);
    expect($job->retryDelay(now()->subMinute()->toRfc7231String()))->toBe(1);
});

it('classifies permanent statuses', function () {
    expect(SendAlert::isPermanentFailure(404))->toBeTrue();
    expect(SendAlert::isPermanentFailure(401))->toBeTrue();
    expect(SendAlert::isPermanentFailure(429))->toBeFalse();
    expect(SendAlert::isPermanentFailure(408))->toBeFalse();
    expect(SendAlert::isPermanentFailure(500))->toBeFalse();
    expect(SendAlert::isPermanentFailure(302))->toBeFalse();
});
