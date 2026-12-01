<?php

declare(strict_types=1);

namespace Manza\Exception;

use Psr\Http\Message\ResponseInterface;

/**
 * The API error envelope, mirroring the other Manza SDKs' hierarchy:
 * `{ "error": { "type": ..., "message": ..., "param": ... } }`.
 *
 * Match on {@see ApiException::$kind} (`authentication`, `forbidden`,
 * `not_found`, `validation`, `conflict`, `rate_limit`, `server`, `api`)
 * instead of subclassing. A `conflict` (409) carries {@see ApiException::$paymentId}
 * for a duplicate transfer `client_reference`. A `validation` 422 whose
 * `type` is `plan_limit_reached` is thrown as its subclass
 * {@see PlanLimitReachedException}, carrying the cap. A `forbidden` 403
 * whose `type` is `entity_restricted` is thrown as its subclass
 * {@see EntityRestrictedException}.
 *
 * Not final only so {@see PlanLimitReachedException} and
 * {@see EntityRestrictedException} can extend it; don't subclass it yourself.
 */
class ApiException extends \RuntimeException
{
    /**
     * @param string $kind One of: authentication, forbidden, not_found, validation, conflict, rate_limit, server, api
     * @param string|null $type The API's error.type field
     * @param string|null $param The API's error.param field
     * @param int|null $retryAfter Seconds; only set for rate_limit (429)
     * @param string|null $paymentId The API's error.payment_id: the draft that already holds a duplicate client_reference (409)
     * @param array<string, mixed> $body The full decoded error body
     */
    public function __construct(
        public readonly int $status,
        public readonly string $kind,
        public readonly ?string $type,
        string $message,
        public readonly ?string $param,
        public readonly ?string $requestId,
        public readonly ?int $retryAfter,
        public readonly array $body,
        public readonly ?string $paymentId = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromResponse(ResponseInterface $response, array $body): self
    {
        $status = $response->getStatusCode();

        $type = null;
        $message = null;
        $param = null;
        $paymentId = null;
        $payload = $body['error'] ?? null;
        if (\is_array($payload)) {
            $type = \is_string($payload['type'] ?? null) ? $payload['type'] : null;
            $message = \is_string($payload['message'] ?? null) ? $payload['message'] : null;
            $param = \is_string($payload['param'] ?? null) ? $payload['param'] : null;
            $paymentId = \is_string($payload['payment_id'] ?? null) ? $payload['payment_id'] : null;
        }

        $retryAfter = null;
        $kind = match (true) {
            $status === 401 => 'authentication',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 400, $status === 422 => 'validation',
            $status === 409 => 'conflict',
            $status === 429 => 'rate_limit',
            $status >= 500 => 'server',
            default => 'api',
        };
        if ($status === 429) {
            $retry = $response->getHeaderLine('Retry-After');
            $retryAfter = $retry !== '' ? (int) $retry : null;
        }

        if ($message === null || $message === '') {
            $reason = $response->getReasonPhrase();
            $message = $reason !== '' ? $reason : "HTTP {$status}";
        }

        $requestId = $response->getHeaderLine('X-Request-Id');
        $requestId = $requestId !== '' ? $requestId : null;

        if ($status === 422 && $type === 'plan_limit_reached' && \is_array($payload)) {
            return new PlanLimitReachedException(
                status: $status,
                message: $message,
                param: $param,
                requestId: $requestId,
                body: $body,
                limitKind: \is_string($payload['kind'] ?? null) ? $payload['kind'] : null,
                current: \is_int($payload['current'] ?? null) ? $payload['current'] : null,
                max: \is_int($payload['max'] ?? null) ? $payload['max'] : null,
            );
        }

        if ($status === 403 && $type === 'entity_restricted') {
            return new EntityRestrictedException(
                message: $message,
                param: $param,
                requestId: $requestId,
                body: $body,
            );
        }

        return new self(
            status: $status,
            kind: $kind,
            type: $type,
            message: $message,
            param: $param,
            requestId: $requestId,
            retryAfter: $retryAfter,
            body: $body,
            paymentId: $paymentId,
        );
    }
}
