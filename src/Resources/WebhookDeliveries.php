<?php

declare(strict_types=1);

namespace Manza\Resources;

use Manza\Client;
use Manza\Page;
use Manza\Response;

/**
 * The deliveries of webhooks to an endpoint, and their retries. A row
 * carries `id`, `endpoint_id`, `event_type`, `event_id` (null when the
 * payload has none), `status`, `attempts`, `max_attempts`, `response_code`,
 * `response_time_ms`, `next_attempt_at` (pending only), `last_attempted_at`,
 * `completed_at` and `created_at`.
 */
final class WebhookDeliveries extends AbstractResource
{
    /** Delivery `status` values. */
    public const STATUSES = ['pending', 'succeeded', 'failed'];

    /**
     * GET /api/webhook_endpoints/:endpoint_id/deliveries
     *
     * `$status`: failed, pending or succeeded; any other throws a
     * `validation` {@see \Manza\Exception\ApiException} (400, `param`
     * "status"). A deleted endpoint throws a `not_found` one. Needs
     * `webhook_endpoints:read`.
     */
    public function list(string $endpointId, ?string $status = null, ?int $limit = null, ?string $cursor = null): Page
    {
        $filters = self::compact(['status' => $status]);

        return $this->client->listPage(Client::encodePath('api/webhook_endpoints', $endpointId, 'deliveries'), $filters, $limit, $cursor);
    }

    /**
     * GET /api/webhook_deliveries/:id
     *
     * The row plus `payload` (the JSON sent; null for a
     * `payment.authorization_requested` delivery unless the key holds
     * `transfers:authorize`) and `response_body`.
     */
    public function get(string $id): Response
    {
        return $this->client->request('GET', Client::encodePath('api/webhook_deliveries', $id));
    }

    /**
     * POST /api/webhook_deliveries/:id/retry
     *
     * Queues one more attempt of a failed delivery: 202
     * `{delivery_id, status: "queued"}`. A delivery that is not failed, whose
     * endpoint is disabled, or whose transfer-authorization challenge can no
     * longer be answered throws a `validation`
     * {@see \Manza\Exception\ApiException} with `type` "state_error", the
     * reason in its message. Needs `webhook_endpoints:write`.
     */
    public function retry(string $id): Response
    {
        return $this->client->request('POST', Client::encodePath('api/webhook_deliveries', $id, 'retry'));
    }
}
