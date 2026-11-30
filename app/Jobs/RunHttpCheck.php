<?php

namespace App\Jobs;

use App\Models\Monitor;
use App\Support\CheckOutcome;
use App\Support\Http\CappedBody;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RunHttpCheck implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A failing target is a valid result, not a job error; never retry the check. */
    public int $tries = 1;

    /**
     * Bytes of the response body kept for the keyword scan. Everything past this
     * is discarded as it streams in, so a huge or endless body cannot exhaust the
     * worker's memory.
     */
    public const KEYWORD_SCAN_BYTES = 262_144;

    public function __construct(public int $monitorId) {}

    /**
     * Overlap lock keyed by monitor id: two workers never check the same monitor
     * at once, and a duplicate job is dropped rather than requeued. The lock lives
     * at least as long as a check can possibly run (see lockSeconds), so a slow
     * redirect chain can never outlast the lock and let a second concurrent check
     * of the same monitor begin.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->monitorId))
                ->dontRelease()
                ->expireAfter(static::lockSeconds()),
        ];
    }

    /**
     * Worst-case runtime of a single check: the initial request plus every
     * followed redirect, each capped at the per-request timeout ceiling, with a
     * fixed buffer for the body scan and the check/incident writes. The overlap
     * lock is sized from this so it cannot expire while a check is still in flight.
     */
    public static function lockSeconds(): int
    {
        return (1 + Monitor::MAX_REDIRECTS) * Monitor::MAX_TIMEOUT_SECONDS + 15;
    }

    public function handle(): void
    {
        $monitor = Monitor::find($this->monitorId);

        if ($monitor === null || ! $monitor->is_active) {
            return;
        }

        $outcome = $this->performCheck($monitor);

        $monitor->checks()->create([
            'ok' => $outcome->ok,
            'http_status' => $outcome->httpStatus,
            'response_time_ms' => $outcome->responseTimeMs,
            'error' => $outcome->error,
            'checked_at' => now(),
        ]);

        if (! $outcome->ok) {
            Log::warning('check.failed', [
                'monitor_id' => $monitor->id,
                'reason' => $outcome->error,
                'http_status' => $outcome->httpStatus,
            ]);
        }

        $monitor->applyCheckResult($outcome);
    }

    /**
     * Run the request and classify the result. Every throwable from the HTTP call
     * is caught and turned into a failed check: the check can fail, the job cannot.
     */
    protected function performCheck(Monitor $monitor): CheckOutcome
    {
        // A status-only check keeps none of the body; a keyword check keeps only
        // the leading bytes it scans. Either way memory use is bounded.
        $limit = $monitor->expected_keyword === null ? 0 : static::KEYWORD_SCAN_BYTES;
        $url = $monitor->url;
        $start = hrtime(true);

        // Redirects are followed here rather than by the HTTP client so that each
        // hop gets its own capped sink: only the final response's body is
        // scanned, and the client never shares (and closes) one sink across hops.
        for ($hop = 0; ; $hop++) {
            $body = new CappedBody($limit);

            try {
                $response = $this->fetch($monitor, $url, $body);
            } catch (ConnectionException $e) {
                $body->close();

                return CheckOutcome::failure($this->classifyConnectionError($e));
            } catch (\Throwable $e) {
                $body->close();
                Log::error('check.exception', [
                    'monitor_id' => $monitor->id,
                    'exception' => $e::class,
                ]);

                return CheckOutcome::failure('connection_failed');
            }

            $next = $this->redirectTarget($url, $response);

            if ($next === null) {
                break;
            }

            $body->close();

            // Too many hops, or a redirect to a non-HTTP scheme, is a failed check.
            if ($hop >= Monitor::MAX_REDIRECTS || $next === false) {
                return CheckOutcome::failure('connection_failed');
            }

            $url = $next;
        }

        $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);
        $status = $response->status();

        try {
            if ($status !== $monitor->expected_status) {
                return CheckOutcome::failure('status_mismatch:'.$status, $status, $elapsedMs);
            }

            if ($monitor->expected_keyword !== null
                && stripos($body->contents(), $monitor->expected_keyword) === false) {
                return CheckOutcome::failure('keyword_missing', $status, $elapsedMs);
            }

            return CheckOutcome::success($status, $elapsedMs);
        } finally {
            $body->close();
        }
    }

    /** One request with redirects disabled, streaming the body into the capped sink. */
    protected function fetch(Monitor $monitor, string $url, CappedBody $body): Response
    {
        return Http::withUserAgent(config('uptime.http_user_agent'))
            ->timeout($monitor->timeout_seconds)
            ->withOptions([
                'allow_redirects' => false,
                'sink' => $body->resource(),
            ])
            ->get($url);
    }

    /**
     * Where a response redirects to: the absolute URL to follow, null when it is
     * not a redirect (a 3xx without a Location is treated as final, as the HTTP
     * client did), or false when the target is not an http(s) URL.
     */
    protected function redirectTarget(string $from, Response $response): string|false|null
    {
        $location = $response->header('Location');

        if (! $response->redirect() || $location === '') {
            return null;
        }

        $target = UriResolver::resolve(new Uri($from), new Uri($location));

        return in_array(strtolower($target->getScheme()), ['http', 'https'], true)
            ? (string) $target
            : false;
    }

    protected function classifyConnectionError(ConnectionException $e): string
    {
        $message = strtolower($e->getMessage());

        return match (true) {
            str_contains($message, 'timed out'),
            str_contains($message, 'timeout'),
            str_contains($message, 'error 28') => 'timeout',
            str_contains($message, 'ssl'),
            str_contains($message, 'certificate'),
            str_contains($message, 'error 35'),
            str_contains($message, 'error 60') => 'tls_error',
            default => 'connection_failed',
        };
    }
}
