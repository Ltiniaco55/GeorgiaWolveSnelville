<?php

namespace App\Mail;

use App\Models\Registration;
use App\Models\SubscriptionPayment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the parent or guardian, in the language of the registration, after a
 * failed renewal charge (one per failed attempt): nothing is cancelled, Stripe
 * retries the card, and the Stripe invoice page lets the family pay now with
 * another card. Until there is a Customer Portal, the club is the contact.
 */
class SubscriptionPaymentFailed extends Mailable
{
    public function __construct(public Registration $registration, public SubscriptionPayment $payment, public string $invoiceUrl)
    {
        $this->locale($registration->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('registration.payment_failed.subject', ['plan' => __('registration.plan_names.'.$this->registration->type->value)]));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.subscription-payment-failed', with: [
            'clubEmail' => config('club.email'),
            'clubPhone' => config('club.phone'),
            'clubWhatsapp' => config('club.social.whatsapp'),
        ]);
    }
}
