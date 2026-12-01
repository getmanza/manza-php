<?php

declare(strict_types=1);

namespace Manza\Internal;

use Manza\Exception\ApiException;
use Manza\ListenerClosed;
use Manza\ListenerEvent;

/**
 * Parses server-sent events from the chunks of one listen-stream
 * connection. {@see SseFrameParser::lastId()} advances only once a frame is
 * complete, so a drop mid-frame re-delivers it.
 *
 * @internal
 */
final class SseFrameParser
{
    private string $buffer = '';
    private ?string $event = null;
    /** @var list<string> */
    private array $data = [];
    private ?string $id = null;

    public function __construct(private ?string $lastId)
    {
    }

    public function lastId(): ?string
    {
        return $this->lastId;
    }

    /**
     * Returns a ListenerEvent per complete webhook frame and a
     * ListenerClosed for listener_closed; skips comments (heartbeats) and any
     * other event.
     *
     * @return list<ListenerEvent|ListenerClosed>
     *
     * @throws ApiException on a malformed frame
     */
    public function feed(string $chunk): array
    {
        // Scan only what arrived since the last newline search: a chunked
        // stream feeds one byte at a time.
        $from = \strlen($this->buffer);
        $this->buffer .= $chunk;
        $items = [];
        while (($newline = strpos($this->buffer, "\n", $from)) !== false) {
            $line = substr($this->buffer, 0, $newline);
            $this->buffer = substr($this->buffer, $newline + 1);
            $from = 0;
            if (str_ends_with($line, "\r")) {
                $line = substr($line, 0, -1);
            }

            if ($line === '') {
                $item = $this->dispatch();
                if ($item !== null) {
                    $items[] = $item;
                }
            } else {
                $this->field($line);
            }
        }

        return $items;
    }

    private function field(string $line): void
    {
        if (str_starts_with($line, ':')) {
            return;
        }

        [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }

        if ($name === 'event') {
            $this->event = $value;
        } elseif ($name === 'data') {
            $this->data[] = $value;
        } elseif ($name === 'id' && !str_contains($value, "\0")) {
            $this->id = $value;
        }
    }

    /**
     * A frame without its own id line carries the last one (the SSE
     * last-event-ID rule).
     */
    private function dispatch(): ListenerEvent|ListenerClosed|null
    {
        $streamId = $this->id ?? $this->lastId;
        $item = match ($this->event) {
            'webhook' => $this->webhookEvent($streamId),
            'listener_closed' => $this->listenerClosed(),
            default => null,
        };
        $this->lastId = $streamId;
        $this->event = null;
        $this->data = [];
        $this->id = null;

        return $item;
    }

    /** A frame without a body would be forwarded as an empty POST. */
    private function webhookEvent(?string $streamId): ListenerEvent
    {
        $frame = $this->parseData();
        $id = $frame['id'] ?? null;
        $eventType = $frame['event_type'] ?? null;
        $eventId = $frame['event_id'] ?? null;
        $body = $frame['body'] ?? null;
        foreach ([$id, $eventType, $eventId, $body] as $value) {
            if (!\is_string($value) || $value === '') {
                throw self::malformed(sprintf(
                    'malformed webhook frame %s: missing id, event_type, event_id or body',
                    json_encode($streamId, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
                ));
            }
        }

        /** @var string $id @var string $eventType @var string $eventId @var string $body */
        return new ListenerEvent($id, $eventType, $eventId, $body, $streamId);
    }

    private function listenerClosed(): ListenerClosed
    {
        $frame = $this->parseData();

        return new ListenerClosed(
            \is_string($frame['id'] ?? null) ? $frame['id'] : null,
            \is_string($frame['reason'] ?? null) ? $frame['reason'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseData(): array
    {
        try {
            $parsed = json_decode(implode("\n", $this->data), false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw self::malformed('malformed frame: ' . $e->getMessage());
        }
        if (!$parsed instanceof \stdClass) {
            throw self::malformed('malformed frame: data is not a JSON object');
        }

        return get_object_vars($parsed);
    }

    /** Not retried: a malformed frame is a bug, not a dropped connection. */
    private static function malformed(string $message): ApiException
    {
        return new ApiException(
            status: 200,
            kind: 'api',
            type: null,
            message: $message,
            param: null,
            requestId: null,
            retryAfter: null,
            body: [],
        );
    }
}
