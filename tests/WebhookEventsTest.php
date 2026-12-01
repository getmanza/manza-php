<?php

declare(strict_types=1);

namespace Manza\Tests;

use Manza\Resources\WebhookDeliveries;
use Manza\Reversal;
use Manza\WebhookEvents;
use PHPUnit\Framework\TestCase;

/**
 * The reversal event names and the known reversal values: open strings, so
 * these are constants, never closed enums.
 */
final class WebhookEventsTest extends TestCase
{
    public function testNamesTheSixReversalEvents(): void
    {
        $this->assertSame(
            [
                'payment_link.refunded',
                'payment_link.charged_back',
                'payment_link.dispute_opened',
                'checkout_session.refunded',
                'checkout_session.charged_back',
                'checkout_session.dispute_opened',
            ],
            [
                WebhookEvents::PAYMENT_LINK_REFUNDED,
                WebhookEvents::PAYMENT_LINK_CHARGED_BACK,
                WebhookEvents::PAYMENT_LINK_DISPUTE_OPENED,
                WebhookEvents::CHECKOUT_SESSION_REFUNDED,
                WebhookEvents::CHECKOUT_SESSION_CHARGED_BACK,
                WebhookEvents::CHECKOUT_SESSION_DISPUTE_OPENED,
            ],
        );
    }

    public function testNamesTheKnownReversalKindsStatusesAndResolution(): void
    {
        $this->assertSame(['refund', 'chargeback'], [Reversal::KIND_REFUND, Reversal::KIND_CHARGEBACK]);
        $this->assertSame(
            ['pending', 'completed', 'cancelled'],
            [Reversal::STATUS_PENDING, Reversal::STATUS_COMPLETED, Reversal::STATUS_CANCELLED],
        );
        $this->assertSame('won', Reversal::RESOLUTION_WON);
    }

    public function testNamesTheDeliveryStatuses(): void
    {
        $this->assertSame(['pending', 'succeeded', 'failed'], WebhookDeliveries::STATUSES);
    }
}
