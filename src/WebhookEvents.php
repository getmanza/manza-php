<?php

declare(strict_types=1);

namespace Manza;

/**
 * Webhook event type names, for `webhookEndpoints->create(['events' => ...])`,
 * `webhookListeners->create(events: ...)` and matching a delivery's
 * `event_type` (the `event` of its payload). The API adds events over time:
 * treat `event_type` as an open string and ignore names you do not handle.
 */
final class WebhookEvents
{
    /**
     * A payment link's card payment was refunded, charged back, or (South
     * Africa only) disputed. `data` carries `payment_link`, `card_topup_id`
     * and `reversal` (see {@see Reversal}). Sent only to an endpoint
     * subscribed to the event by name.
     */
    public const PAYMENT_LINK_REFUNDED = 'payment_link.refunded';
    public const PAYMENT_LINK_CHARGED_BACK = 'payment_link.charged_back';
    public const PAYMENT_LINK_DISPUTE_OPENED = 'payment_link.dispute_opened';

    /**
     * The same for a checkout session: `data` carries `checkout_session`,
     * `card_topup_id` and `reversal`.
     */
    public const CHECKOUT_SESSION_REFUNDED = 'checkout_session.refunded';
    public const CHECKOUT_SESSION_CHARGED_BACK = 'checkout_session.charged_back';
    public const CHECKOUT_SESSION_DISPUTE_OPENED = 'checkout_session.dispute_opened';

    private function __construct()
    {
    }
}
