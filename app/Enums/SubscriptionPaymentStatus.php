<?php

namespace App\Enums;

/**
 * A subscription invoice: Paid (invoice.paid) or Failed (its last attempt
 * failed; Stripe retries it).
 */
enum SubscriptionPaymentStatus: string
{
    case Paid = 'paid';
    case Failed = 'failed';
}
