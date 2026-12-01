<?php

declare(strict_types=1);

namespace Manza\Exception;

/**
 * A 403 whose `type` is `entity_restricted`: staff keep the entity
 * read-only, so every endpoint refuses until the restriction is lifted.
 * Retrying does not help; contact Manza support.
 *
 * Its {@see ApiException::$kind} stays `forbidden`, so a catch on
 * {@see ApiException} still sees it.
 */
final class EntityRestrictedException extends ApiException
{
    /**
     * @param array<string, mixed> $body The full decoded error body
     */
    public function __construct(
        string $message,
        ?string $param,
        ?string $requestId,
        array $body,
    ) {
        parent::__construct(
            status: 403,
            kind: 'forbidden',
            type: 'entity_restricted',
            message: $message,
            param: $param,
            requestId: $requestId,
            retryAfter: null,
            body: $body,
        );
    }
}
