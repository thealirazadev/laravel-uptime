<?php

use App\Jobs\RunHttpCheck;
use App\Models\Monitor;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function runCheck(Monitor $monitor): void
{
    (new RunHttpCheck($monitor->id))->handle();
}

it('records an ok check when the status matches', function () {
    Http::fake(['*' => Http::response('OK', 200)]);
    $monitor = Monitor::factory()->create(['expected_status' => 200]);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeTrue();
    expect($check->http_status)->toBe(200);
    expect($check->error)->toBeNull();
    expect($monitor->fresh()->consecutive_successes)->toBe(1);
});

it('records a status mismatch failure', function () {
    Http::fake(['*' => Http::response('', 503)]);
    $monitor = Monitor::factory()->create(['expected_status' => 200]);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeFalse();
    expect($check->error)->toBe('status_mismatch:503');
    expect($check->http_status)->toBe(503);
});

it('passes when the expected keyword is present (case-insensitive)', function () {
    Http::fake(['*' => Http::response('<h1>WELCOME back</h1>', 200)]);
    $monitor = Monitor::factory()->create(['expected_keyword' => 'Welcome']);

    runCheck($monitor);

    expect($monitor->checks()->sole()->ok)->toBeTrue();
});

it('matches a non-ASCII keyword case-insensitively too', function () {
    Http::fake([
        'de.example/*' => Http::response('<h1>ÜBERSICHT</h1>', 200),
        'fr.example/*' => Http::response('<h1>ÉTAT DU SERVICE</h1>', 200),
    ]);
    $german = Monitor::factory()->create(['url' => 'https://de.example/', 'expected_keyword' => 'übersicht']);
    $french = Monitor::factory()->create(['url' => 'https://fr.example/', 'expected_keyword' => 'État du service']);

    runCheck($german);
    runCheck($french);

    expect($german->checks()->sole()->ok)->toBeTrue();
    expect($french->checks()->sole()->ok)->toBeTrue();
});

it('fails when the expected keyword is missing', function () {
    Http::fake(['*' => Http::response('<h1>Nope</h1>', 200)]);
    $monitor = Monitor::factory()->create(['expected_keyword' => 'Welcome']);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeFalse();
    expect($check->error)->toBe('keyword_missing');
});

it('only scans the first 256 KB of the body for the keyword', function () {
    $padding = str_repeat('a', RunHttpCheck::KEYWORD_SCAN_BYTES);
    Http::fake([
        'early.example/*' => Http::response('Welcome'.$padding, 200),
        'late.example/*' => Http::response($padding.'Welcome', 200),
    ]);
    $early = Monitor::factory()->create(['url' => 'https://early.example/', 'expected_keyword' => 'Welcome']);
    $late = Monitor::factory()->create(['url' => 'https://late.example/', 'expected_keyword' => 'Welcome']);

    runCheck($early);
    runCheck($late);

    expect($early->checks()->sole()->ok)->toBeTrue();
    expect($late->checks()->sole()->error)->toBe('keyword_missing');
});

it('scans only the final response body after a redirect', function () {
    Http::fake([
        'hop.example/*' => Http::response('Welcome from the redirect', 302, ['Location' => 'https://land.example/']),
        'land.example/*' => Http::response('Landing page', 200),
    ]);
    $monitor = Monitor::factory()->create(['url' => 'https://hop.example/', 'expected_keyword' => 'Welcome']);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeFalse();
    expect($check->error)->toBe('keyword_missing');
});

it('resolves a relative redirect against the current url', function () {
    Http::fake([
        'rel.example/start' => Http::response('', 301, ['Location' => '/landing?x=1']),
        'rel.example/landing*' => Http::response('Welcome', 200),
    ]);
    $monitor = Monitor::factory()->create(['url' => 'https://rel.example/start', 'expected_keyword' => 'Welcome']);

    runCheck($monitor);

    expect($monitor->checks()->sole()->ok)->toBeTrue();
    Http::assertSent(fn ($request) => $request->url() === 'https://rel.example/landing?x=1');
});

it('fails a redirect to a non-http scheme without following it', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'file:///etc/passwd'])]);
    $monitor = Monitor::factory()->create(['url' => 'https://scheme.example/']);

    runCheck($monitor);

    expect($monitor->checks()->sole()->error)->toBe('connection_failed');
    Http::assertSentCount(1);
});

it('treats a 3xx without a location as the final response', function () {
    Http::fake(['*' => Http::response('', 304)]);
    $monitor = Monitor::factory()->create(['expected_status' => 304]);

    runCheck($monitor);

    expect($monitor->checks()->sole()->ok)->toBeTrue();
});

it('classifies a timeout without throwing from the job', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeFalse();
    expect($check->error)->toBe('timeout');
    expect($check->response_time_ms)->toBeNull();
});

it('classifies a generic connection failure', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    expect($monitor->checks()->sole()->error)->toBe('connection_failed');
});

it('classifies by the curl error number, not by words in the target url', function (string $message, string $expected) {
    Http::fake(fn () => throw new ConnectionException($message));
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    expect($monitor->checks()->sole()->error)->toBe($expected);
})->with([
    'dns failure for a host named ssl' => [
        'cURL error 6: Could not resolve host: ssl.example.com (see https://curl.se/libcurl/c/libcurl-errors.html) for https://ssl.example.com/',
        'connection_failed',
    ],
    'refused connection to a timeout path' => [
        'cURL error 7: Failed to connect to example.com port 443 (see https://curl.se/libcurl/c/libcurl-errors.html) for https://example.com/timeout',
        'connection_failed',
    ],
    'expired certificate' => [
        'cURL error 60: SSL certificate problem: certificate has expired (see https://curl.se/libcurl/c/libcurl-errors.html) for https://example.com/',
        'tls_error',
    ],
    'handshake failure' => [
        'cURL error 35: OpenSSL SSL_connect: Connection reset by peer (see https://curl.se/libcurl/c/libcurl-errors.html) for https://example.com/',
        'tls_error',
    ],
    'operation timed out' => [
        'cURL error 28: Operation timed out after 10001 milliseconds (see https://curl.se/libcurl/c/libcurl-errors.html) for https://example.com/',
        'timeout',
    ],
]);

it('reads the curl error number from the underlying transfer exception', function () {
    Http::fake(function ($request) {
        $guzzle = new ConnectException(
            'handshake failed',
            new Request('GET', 'https://example.com/'),
            null,
            ['errno' => 35],
        );

        throw new ConnectionException('handshake failed', 0, $guzzle);
    });
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    expect($monitor->checks()->sole()->error)->toBe('tls_error');
});

it('falls back to keywords only outside the url when there is no error number', function (string $message, string $expected) {
    Http::fake(fn () => throw new ConnectionException($message));
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    expect($monitor->checks()->sole()->error)->toBe($expected);
})->with([
    'timed out' => ['Read timed out', 'timeout'],
    'ssl word in the url only' => ['Connection refused for https://ssl.example.com/timeout', 'connection_failed'],
    'certificate' => ['peer certificate rejected', 'tls_error'],
]);

it('follows a redirect and evaluates the final response', function () {
    Http::fake([
        'redirect.example/*' => Http::response('', 301, ['Location' => 'https://final.example/']),
        'final.example/*' => Http::response('OK', 200),
    ]);
    $monitor = Monitor::factory()->create([
        'url' => 'https://redirect.example/',
        'expected_status' => 200,
    ]);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeTrue();
    expect($check->http_status)->toBe(200);
});

it('checks the redirect itself when the monitor expects a redirect status', function (int $expected, int $served, bool $ok) {
    // A monitor that watches an http -> https redirect expects the 301; the
    // page behind it is not what it describes.
    Http::fake([
        'http://redirect.example/*' => Http::response('', $served, ['Location' => 'https://redirect.example/']),
        'https://redirect.example/*' => Http::response('OK', 200),
    ]);
    $monitor = Monitor::factory()->create([
        'url' => 'http://redirect.example/',
        'expected_status' => $expected,
    ]);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBe($ok)
        ->and($check->http_status)->toBe($served);
    Http::assertSentCount(1);
})->with([
    'redirect as expected' => [301, 301, true],
    'different redirect' => [301, 302, false],
]);

it('turns an over-long redirect chain into a failed check, not a job error', function () {
    // Every hop 301s onward, so the redirect cap is exceeded; the resulting
    // Guzzle exception must be caught and recorded as a failed check.
    Http::fake(['*' => Http::response('', 301, ['Location' => 'https://loop.example/next'])]);
    $monitor = Monitor::factory()->create([
        'url' => 'https://loop.example/',
        'expected_status' => 200,
    ]);

    runCheck($monitor);

    $check = $monitor->checks()->sole();
    expect($check->ok)->toBeFalse();
    expect($check->error)->toBe('connection_failed');
    // The initial request plus the maximum number of followed redirects.
    Http::assertSentCount(1 + Monitor::MAX_REDIRECTS);
});

it('writes exactly one check row per run', function () {
    Http::fake(['*' => Http::response('OK', 200)]);
    $monitor = Monitor::factory()->create();

    runCheck($monitor);

    expect($monitor->checks()->count())->toBe(1);
});

it('does nothing for a paused monitor', function () {
    Http::fake(['*' => Http::response('OK', 200)]);
    $monitor = Monitor::factory()->paused()->create();

    runCheck($monitor);

    expect($monitor->checks()->count())->toBe(0);
    Http::assertNothingSent();
});

it('holds the overlap lock at least as long as a check can run', function () {
    $overlap = collect((new RunHttpCheck(1))->middleware())
        ->first(fn ($middleware) => $middleware instanceof WithoutOverlapping);

    // A check follows the initial request plus every redirect, each capped at the
    // per-request timeout ceiling. The lock must outlast that whole worst case so a
    // slow redirect chain can never let a second concurrent check of the same
    // monitor begin.
    $worstCaseRuntime = (1 + Monitor::MAX_REDIRECTS) * Monitor::MAX_TIMEOUT_SECONDS;

    expect($overlap)->not->toBeNull();
    expect($overlap->expiresAfter)->toBeGreaterThanOrEqual($worstCaseRuntime);
});

it('drops a duplicate job that cannot acquire the overlap lock', function () {
    Http::fake(['*' => Http::response('OK', 200)]);
    $monitor = Monitor::factory()->create();

    $lock = Cache::lock('laravel-queue-overlap:'.RunHttpCheck::class.':'.$monitor->id, 60);
    expect($lock->get())->toBeTrue();

    // Dispatch goes through the sync queue, which applies the job middleware.
    RunHttpCheck::dispatch($monitor->id);

    expect($monitor->checks()->count())->toBe(0);

    $lock->release();
});
