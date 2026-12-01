<?php

declare(strict_types=1);

namespace Manza\Resources;

use Manza\Client;
use Manza\ListenerClosed;
use Manza\ListenerEvent;
use Manza\Response;
use Manza\WebhookListenerStream;

/**
 * Listen sessions (beta): a copy of the entity's webhook events (and, with
 * `authorizer: true`, its transfer-authorization challenges) streamed to a
 * local tool over server-sent events, with no public endpoint. The server
 * sends bodies unsigned: sign each one when you forward it, with the
 * session's `signing_secret` ({@see \Manza\Webhook::sign()}).
 *
 *     $listener = $client->webhookListeners->create(events: ['payment_link.paid'])->body;
 *     foreach ($client->webhookListeners->stream($listener) as $event) {
 *         if ($event instanceof \Manza\ListenerEvent) {
 *             // POST $event->body to the local server, signed with $listener['signing_secret']
 *         }
 *     }
 *     $client->webhookListeners->close($listener['id']);
 *
 * Needs the `webhook_listeners:write` scope ({@see WebhookListeners::SCOPE}).
 * Beta: the API may change this surface in a minor release.
 */
final class WebhookListeners extends AbstractResource
{
    /** The API key scope every listen call needs. */
    public const SCOPE = 'webhook_listeners:write';

    /**
     * POST /api/webhook_listeners
     *
     * `$events`: event names to receive; empty (the default) means every
     * subscribable event. `$authorizer: true` also mirrors each
     * `payment.authorization_requested` challenge and needs
     * `transfers:authorize` on the same key.
     *
     * 201 `{id, events, authorizer, expires_at, stream_url, signing_secret}`.
     * The session lasts 12 hours; `signing_secret` is the key's listen
     * secret, the same on every session of that key. An unknown event or a
     * tenth open session throws a `validation` ApiException (`param`
     * "events"), more than 10 creates a minute a `rate_limit` one, and a
     * missing scope a `forbidden` one (`insufficient_scope`).
     *
     * @param list<string> $events
     */
    public function create(array $events = [], bool $authorizer = false): Response
    {
        return $this->client->request('POST', 'api/webhook_listeners', body: [
            'events' => array_values($events),
            'authorizer' => $authorizer,
        ]);
    }

    /**
     * DELETE /api/webhook_listeners/:id
     *
     * Closes the session (204); an open stream gets a final `listener_closed`
     * frame. Another key's session throws a `not_found` ApiException.
     */
    public function close(string $id): Response
    {
        return $this->client->request('DELETE', Client::encodePath('api/webhook_listeners', $id));
    }

    /**
     * GET {stream_url}: reads the session's server-sent event stream. The
     * generator yields a {@see ListenerEvent} per webhook (its `body` the
     * exact JSON text to forward), then a {@see ListenerClosed} when the
     * session is closed, revoked or its key changed, which ends the stream
     * and is also its return value (`$generator->getReturn()`). Nothing is
     * sent until you start iterating.
     *
     * `$listener`: the create response (its body array or the
     * {@see Response}), or its `stream_url`. `$lastEventId`: resume after a
     * {@see ListenerEvent::$streamId} seen earlier (the server keeps about 5
     * minutes of frames).
     *
     * A dropped connection is reopened with `Last-Event-ID`, backing off from
     * 0.5s to 10s (at least a 429's `Retry-After`), so no frame the server
     * still keeps is lost or repeated. Throws, ending the stream:
     * - the {@see \Manza\Exception\ApiException} for the status of a refused
     *   connect: kind `forbidden` for a 403 (how the API refuses a connect, a
     *   reconnect to an expired or closed session included: create a new
     *   one), `not_found` for a 404, `authentication` for a 401, and on the
     *   first connect also `rate_limit` (429) or `server` (5xx); a 3xx (never
     *   followed) throws kind `api`;
     * - {@see \Manza\Exception\ConnectionException} when the first connect fails;
     * - an ApiException of kind `api` for a 2xx that is not
     *   `text/event-stream`, a webhook frame without a non-empty `id`,
     *   `event_type`, `event_id` and `body`, or a `listener_closed` frame
     *   whose data is not a JSON object;
     * - `\InvalidArgumentException` when `stream_url` is missing, blank or has
     *   no path;
     * - {@see \Manza\Exception\ConfigurationException} without `allow_url_fopen`
     *   (below).
     *
     * The stream is always read on the client's base URL: an absolute
     * `stream_url` gives only its path and query, so the API key never leaves
     * the API host (staging answers with a legacy host). A 429, a 5xx or a
     * transport error after the stream first opened is retried. The stream
     * goes through the client's Guzzle client with the `stream` option, which
     * Guzzle's default client honours through the PHP stream wrapper: without
     * `allow_url_fopen` the client's own Guzzle client cannot stream and this
     * throws {@see \Manza\Exception\ConfigurationException}; an `$httpClient`
     * you pass must have a handler that supports the option.
     *
     * @param array<string, mixed>|Response|string $listener
     * @return \Generator<int, ListenerEvent|ListenerClosed, mixed, ListenerClosed>
     */
    public function stream(array|Response|string $listener, ?string $lastEventId = null): \Generator
    {
        return (new WebhookListenerStream($this->client, self::streamUrlOf($listener), $lastEventId))->events();
    }

    /**
     * @param array<string, mixed>|Response|string $listener
     */
    private static function streamUrlOf(array|Response|string $listener): string
    {
        if ($listener instanceof Response) {
            $listener = $listener->body;
        }
        if (\is_array($listener)) {
            $url = $listener['stream_url'] ?? null;

            return \is_string($url) ? $url : '';
        }

        return $listener;
    }
}
