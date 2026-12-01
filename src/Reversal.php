<?php

declare(strict_types=1);

namespace Manza;

/**
 * A refund or chargeback on a card payment: the `reversal` of a reversal
 * webhook and each entry of a checkout session's `transaction.reversals`.
 * Fields: `id`, `kind`, `status`, `amount` (a decimal string),
 * `currency_code`, `occurred_at`, `completed_at` (null while pending) and
 * `resolution` (null until resolved). `kind`, `status` and `resolution` are
 * open strings: the constants name the values known today, and the API may
 * send others.
 */
final class Reversal
{
    public const KIND_REFUND = 'refund';
    public const KIND_CHARGEBACK = 'chargeback';

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    /** A chargeback the merchant won (its status is cancelled). */
    public const RESOLUTION_WON = 'won';

    private function __construct()
    {
    }
}
