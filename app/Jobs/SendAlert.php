<?php

namespace App\Jobs;

use App\Models\AlertChannel;
use App\Models\Incident;
use App\Support\Alerts\AlertPayload;
use App\Support\Alerts\AlertSender;
use App\Support\Alerts\MailSender;
use App\Support\Alerts\SlackSender;
use App\Support\Alerts\WebhookSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SendAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(
        public int $channelId,
        public AlertPayload $payload,
        public ?int $incidentId = null,
    ) {}

    public function handle(): void
    {
        $channel = AlertChannel::find($this->channelId);

        // A channel detached or disabled after dispatch is silently skipped.
        if ($channel === null || ! $channel->is_enabled) {
            return;
        }

        try {
            $this->senderFor($channel->type)->send($channel, $this->payload);
        } catch (Throwable $e) {
            // Re-throw with a message free of the channel URL/secret. The queue
            // worker logs the thrown exception on every failed attempt, so the
            // original (URL-bearing) exception must never escape this method.
            $response = $e instanceof RequestException ? $e->response : null;
            $status = $response?->status();

            $sanitized = new RuntimeException(
                'Alert delivery failed'.($status ? " (HTTP {$status})" : '')." for channel #{$channel->id}."
            );

            // A rejected request (bad URL, revoked webhook, invalid payload) will
            // be rejected again: fail now so the timeline shows alert_failed
            // immediately instead of after two pointless retries.
            if ($status !== null && static::isPermanentFailure($status)) {
                $this->fail($sanitized);

                return;
            }

            // Rate limited: wait as long as the receiver asked before the next
            // attempt, unless this was the last one.
            if ($status === 429 && $this->attempts() < $this->tries) {
                $this->release($this->retryDelay($response->header('Retry-After')));

                return;
            }

            throw $sanitized;
        }

        $this->recordEvent('alert_sent', 'Alert sent via '.ucfirst($channel->type)." ({$channel->name}).");
        Log::info('alert.sent', [
            'channel_id' => $channel->id,
            'event' => $this->payload->event,
        ]);
    }

    /** Runs once, after the final retry fails. One channel's failure never touches another. */
    public function failed(?Throwable $exception): void
    {
        $channel = AlertChannel::find($this->channelId);
        $label = $channel ? ucfirst($channel->type)." ({$channel->name})" : "channel #{$this->channelId}";

        $this->recordEvent('alert_failed', "Alert failed via {$label}.");

        // The reason is the sanitized message from handle(): never a URL or secret.
        Log::warning('alert.send_failed', [
            'channel_id' => $this->channelId,
            'event' => $this->payload->event,
            'reason' => $exception?->getMessage(),
        ]);
    }

    /** Longest Retry-After the job honours; a larger value is clamped to this. */
    public const MAX_RETRY_AFTER_SECONDS = 3600;

    /**
     * True for HTTP statuses that retrying cannot fix: every 4xx except request
     * timeout (408), conflict (409), too early (425) and rate limiting (429).
     */
    public static function isPermanentFailure(int $status): bool
    {
        return $status >= 400 && $status < 500 && ! in_array($status, [408, 409, 425, 429], true);
    }

    /**
     * Seconds to wait before the next attempt after a 429: the receiver's
     * Retry-After (delta-seconds or an HTTP date), clamped to one hour, or the
     * job's own backoff for this attempt when the header is missing or invalid.
     */
    public function retryDelay(?string $retryAfter): int
    {
        $retryAfter = trim((string) $retryAfter);
        $seconds = null;

        if (ctype_digit($retryAfter)) {
            $seconds = (int) $retryAfter;
        } elseif ($retryAfter !== '' && ($timestamp = strtotime($retryAfter)) !== false) {
            $seconds = $timestamp - now()->getTimestamp();
        }

        if ($seconds === null) {
            $index = max(0, $this->attempts() - 1);

            return $this->backoff[$index] ?? $this->backoff[array_key_last($this->backoff)];
        }

        return min(max($seconds, 1), static::MAX_RETRY_AFTER_SECONDS);
    }

    protected function senderFor(string $type): AlertSender
    {
        return match ($type) {
            'mail' => new MailSender,
            'slack' => new SlackSender,
            default => new WebhookSender,
        };
    }

    protected function recordEvent(string $type, string $message): void
    {
        if ($this->incidentId === null) {
            return;
        }

        Incident::find($this->incidentId)?->recordEvent($type, $message);
    }
}
