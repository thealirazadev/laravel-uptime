<?php

namespace App\Jobs;

use App\Models\Monitor;
use App\Support\CheckOutcome;
use App\Support\Http\CappedBody;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RunHttpCheck implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Worst-case runtime of a single check in seconds: the initial request plus
     * every followed redirect, each capped at the per-request timeout ceiling,
     * with a fixed buffer for the body scan and the check/incident writes.
     */
    public const MAX_RUNTIME_SECONDS = (1 + Monitor::MAX_REDIRECTS) * Monitor::MAX_TIMEOUT_SECONDS + 15;

    /**
     * Worker timeout for this job. Without it the worker's default (60 s) would
     * kill a legitimately slow check part way through its redirect chain. The
     * queue connection's retry_after must stay above this value, or a check
     * still in flight is handed to a second worker.
     */
    public int $timeout = self::MAX_RUNTIME_SECONDS;

    /**
     * How long a queued check counts as pending for its monitor. While one is
     * queued or running, the dispatcher's next claim for that monitor adds no
     * second job, so a backlog holds at most one check per monitor instead of
     * one per missed interval. The ceiling only matters if a job is lost
     * without failing (a flushed queue): checks then resume after it.
     */
    public int $uniqueFor = 900;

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
     * The overlap lock lasts the worst-case check runtime (MAX_RUNTIME_SECONDS),
     * so it cannot expire while a check is still in flight.
     */
    public static function lockSeconds(): int
    {
        return static::MAX_RUNTIME_SECONDS;
    }

    /** One pending check per monitor; see $uniqueFor. */
    public function uniqueId(): string
    {
        return (string) $this->monitorId;
    }

    public function handle(): void
    {
        $monitor = Monitor::find($this->monitorId);

        if ($monitor === null || ! $monitor->is_active) {
            return;
        }

        $outcome = $this->performCheck($monitor);

        // The request can run for minutes. If the monitor was paused, deleted,
        // pointed at another URL or given another expected status or keyword
        // meanwhile, this verdict no longer describes it: drop it rather than
        // record it, open an incident or alert.
        $current = $monitor->applyToCurrent(function (Monitor $current) use ($outcome): void {
            $current->checks()->create([
                'ok' => $outcome->ok,
                'http_status' => $outcome->httpStatus,
                'response_time_ms' => $outcome->responseTimeMs,
                'error' => $outcome->error,
                'checked_at' => now(),
            ]);

            $current->applyCheckResult($outcome);
        }, ['url', 'expected_status', 'expected_keyword']);

        if ($current === null) {
            Log::info('check.discarded', ['monitor_id' => $monitor->id]);

            return;
        }

        if (! $outcome->ok) {
            Log::warning('check.failed', [
                'monitor_id' => $monitor->id,
                'reason' => $outcome->error,
                'http_status' => $outcome->httpStatus,
            ]);
        }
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

        // A monitor that expects a 3xx is watching the redirect itself (an
        // http -> https hop, a moved page). Following it would judge the page
        // behind it, whose status can never be the expected 3xx.
        $followRedirects = $monitor->expected_status < 300 || $monitor->expected_status > 399;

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

            $next = $followRedirects ? $this->redirectTarget($url, $response) : null;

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
                && ! static::containsKeyword($body->contents(), $monitor->expected_keyword)) {
                return CheckOutcome::failure('keyword_missing', $status, $elapsedMs);
            }

            return CheckOutcome::success($status, $elapsedMs);
        } finally {
            $body->close();
        }
    }

    /**
     * Case-insensitive keyword match. stripos() only folds ASCII letters, so a
     * keyword such as "übersicht" never matched "ÜBERSICHT"; a keyword with
     * any other character is compared as UTF-8 instead. Bytes that are not
     * valid UTF-8 (a legacy charset) cannot match it, but are no error.
     */
    protected static function containsKeyword(string $haystack, string $keyword): bool
    {
        if (mb_check_encoding($keyword, 'ASCII')) {
            return stripos($haystack, $keyword) !== false;
        }

        return mb_stripos($haystack, $keyword, 0, 'UTF-8') !== false;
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

    /**
     * cURL error numbers that mean the TLS handshake or certificate failed.
     * 28 (operation timed out) is the only timeout code; anything else is a
     * plain connection failure.
     */
    protected const CURL_TLS_ERRORS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98];

    protected const CURL_TIMEOUT = 28;

    /**
     * Classify a failed request by its cURL error number. The message also
     * carries the target URL, so matching words in it would misfile, say, a DNS
     * failure for "ssl.example.com" as a TLS error or any URL containing
     * "timeout" as a timeout. Words are only a fallback when no cURL error
     * number is available, and then only with URLs stripped out first.
     */
    protected function classifyConnectionError(ConnectionException $e): string
    {
        $errno = $this->curlErrorNumber($e);

        if ($errno !== null) {
            return match (true) {
                $errno === self::CURL_TIMEOUT => 'timeout',
                in_array($errno, self::CURL_TLS_ERRORS, true) => 'tls_error',
                default => 'connection_failed',
            };
        }

        $message = strtolower((string) preg_replace('~[a-z][a-z0-9+.-]*://\S+~i', '', $e->getMessage()));

        return match (true) {
            str_contains($message, 'timed out'),
            str_contains($message, 'timeout') => 'timeout',
            str_contains($message, 'ssl'),
            str_contains($message, 'certificate') => 'tls_error',
            default => 'connection_failed',
        };
    }

    /** The cURL error number behind a connection failure, if there is one. */
    protected function curlErrorNumber(ConnectionException $e): ?int
    {
        $previous = $e->getPrevious();

        if ($previous instanceof GuzzleConnectException || $previous instanceof GuzzleRequestException) {
            $errno = $previous->getHandlerContext()['errno'] ?? null;

            if (is_int($errno) && $errno > 0) {
                return $errno;
            }
        }

        return preg_match('/\bcURL error (\d+)\b/i', $e->getMessage(), $matches) === 1
            ? (int) $matches[1]
            : null;
    }
}
