<?php

namespace App\Enums;

/**
 * Pending: received, the club has been told; on a paid plan, not paid yet.
 * Active: a paid plan whose Stripe Checkout was completed (webhook) and whose
 * family subscription is up to date.
 * PastDue: a renewal charge failed (invoice.payment_failed); Stripe retries it
 * and the next paid invoice makes it Active again. Pending: once Stripe gives
 * up, customer.subscription.deleted must end it, or it stays PastDue.
 */
enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case PastDue = 'past_due';
}
