<?php

namespace App\Support\Http;

use RuntimeException;

/**
 * A response-body sink that keeps at most `$limit` bytes and silently discards
 * the rest.
 *
 * Passed to the HTTP client as its `sink`, it bounds the memory a check uses
 * no matter how large the target's response is: the transfer still runs to
 * completion (so timing and the request timeout behave exactly as before), but
 * only the leading bytes the keyword scan needs are ever held. A limit of 0
 * keeps nothing, which is what a status-only check wants.
 *
 * The cap is applied by a write filter on a php://temp stream rather than by a
 * PSR-7 stream decorator, because both Guzzle's cURL handler and the HTTP
 * fake write into a sink resource with fwrite().
 */
final class CappedBody
{
    public const FILTER = 'uptime.capped_body';

    /** @var resource */
    private $stream;

    private int $kept = 0;

    public function __construct(public readonly int $limit)
    {
        if ($limit < 0) {
            throw new RuntimeException('The body limit cannot be negative.');
        }

        self::registerFilter();

        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary stream for the response body.');
        }

        stream_filter_append($stream, self::FILTER, STREAM_FILTER_WRITE, $this);

        $this->stream = $stream;
    }

    /**
     * The underlying stream, to hand to the HTTP client as its sink.
     *
     * @return resource
     */
    public function resource()
    {
        return $this->stream;
    }

    /** The retained bytes: at most `$limit` of them, from the start of the body. */
    public function contents(): string
    {
        return (string) stream_get_contents($this->stream, -1, 0);
    }

    /** Number of bytes retained so far. */
    public function size(): int
    {
        return $this->kept;
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * Called by the write filter for every chunk: returns the part of the chunk
     * that still fits under the limit and counts it as kept.
     *
     * @internal
     */
    public function accept(string $chunk): string
    {
        $room = $this->limit - $this->kept;

        if ($room <= 0 || $chunk === '') {
            return '';
        }

        if (strlen($chunk) > $room) {
            $chunk = substr($chunk, 0, $room);
        }

        $this->kept += strlen($chunk);

        return $chunk;
    }

    private static function registerFilter(): void
    {
        if (! in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, CappedBodyFilter::class);
        }
    }
}
