<?php

namespace App\Listeners;

use App\Support\RegistrationCheckout;
use Laravel\Cashier\Events\WebhookReceived;

/**
 * Stripe webhook checkout.session.completed (received by Cashier at
 * /stripe/webhook): a family finished paying a registration.
 */
class CompleteRegistrationCheckout
{
    public function __construct(private RegistrationCheckout $checkout) {}

    public function handle(WebhookReceived $event): void
    {
        $session = $event->payload['data']['object'] ?? [];

        if (($event->payload['type'] ?? null) !== 'checkout.session.completed' || ! isset($session['id'], $session['metadata']['registration'])) {
            return;
        }

        $this->checkout->complete($session['id']);
    }
}
