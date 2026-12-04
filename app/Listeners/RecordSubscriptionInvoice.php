<?php

namespace App\Listeners;

use App\Support\SubscriptionInvoices;
use Laravel\Cashier\Events\WebhookReceived;

/**
 * Stripe webhooks invoice.paid and invoice.payment_failed (received by Cashier
 * at /stripe/webhook): a renewal of a family subscription was charged, or the
 * charge failed. Only the invoice id is taken from the body.
 */
class RecordSubscriptionInvoice
{
    public function __construct(private SubscriptionInvoices $invoices) {}

    public function handle(WebhookReceived $event): void
    {
        $invoiceId = $event->payload['data']['object']['id'] ?? null;

        if (! is_string($invoiceId) || ! str_starts_with($invoiceId, 'in_')) {
            return;
        }

        match ($event->payload['type'] ?? null) {
            'invoice.paid' => $this->invoices->paid($invoiceId),
            'invoice.payment_failed' => $this->invoices->failed($invoiceId),
            default => null,
        };
    }
}
