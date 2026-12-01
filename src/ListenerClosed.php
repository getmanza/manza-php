<?php

declare(strict_types=1);

namespace Manza;

/**
 * The `listener_closed` frame that ends a listen session's stream (beta).
 * `$reason` is an open string: `closed`, `revoked` or `key_changed` today.
 */
final class ListenerClosed
{
    public function __construct(
        public readonly ?string $id,
        public readonly ?string $reason,
    ) {
    }
}
