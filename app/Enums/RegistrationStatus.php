<?php

namespace App\Enums;

/**
 * Pending: received, the club has been told; on a paid plan, not paid yet.
 * Active: a paid plan whose Stripe Checkout was completed (webhook) and whose
 * family subscription exists.
 */
enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
}
