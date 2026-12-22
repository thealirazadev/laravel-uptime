<?php

namespace App\Support\Alerts;

use App\Models\AlertChannel;
use Illuminate\Support\Facades\Http;

class SlackSender implements AlertSender
{
    public function send(AlertChannel $channel, AlertPayload $payload): void
    {
        Http::withUserAgent(config('uptime.http_user_agent'))
            ->timeout(10)
            ->post($channel->destination(), ['text' => $this->text($payload)])
            ->throw();
    }

    protected function text(AlertPayload $payload): string
    {
        $monitor = array_map(
            fn ($value) => is_string($value) ? $this->escape($value) : $value,
            $payload->monitor,
        );

        return match ($payload->event) {
            'incident.opened' => sprintf(
                'DOWN: %s (%s) — %s. Since %s.',
                $monitor['name'],
                $monitor['url'],
                $this->escape($payload->incident['summary'] ?? 'check failed'),
                $payload->startedAtHuman(),
            ),
            'incident.closed' => sprintf(
                'RECOVERED: %s (%s). Down %s.',
                $monitor['name'],
                $monitor['url'],
                $payload->durationHuman() ?? 'a moment',
            ),
            'ssl.expiry_warning' => sprintf(
                'SSL: certificate for %s expires in %d days (%s).',
                $monitor['name'],
                $payload->ssl['days_left'],
                $payload->sslExpiresAtHuman(),
            ),
            default => 'Test alert from laravel-uptime.',
        };
    }

    /**
     * Slack reads <...> in message text as a link or a mention (<!channel>)
     * and & as the start of an entity, and asks senders to escape all three.
     * Monitor names and URLs are operator input, so they are escaped before
     * they go into the text.
     */
    protected function escape(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }
}
