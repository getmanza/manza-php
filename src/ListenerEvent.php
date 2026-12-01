<?php

declare(strict_types=1);

namespace Manza;

/**
 * One `webhook` frame of a listen session's stream (beta).
 *
 * `$id` is the delivery id and `$body` the exact JSON text to forward: never
 * re-encode it, a signature covers these bytes. `$streamId` is the frame's
 * SSE id, which `lastEventId` resumes after.
 */
final class ListenerEvent
{
    public function __construct(
        public readonly string $id,
        public readonly string $eventType,
        public readonly string $eventId,
        public readonly string $body,
        public readonly ?string $streamId,
    ) {
    }
}
