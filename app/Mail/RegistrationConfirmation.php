<?php

namespace App\Mail;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the parent or guardian, in the language of the form: what was received and
 * what comes next. For a paid plan it is sent once Stripe confirms the payment
 * (welcome, with the next charge), or right away if the family was not sent to
 * Checkout (the club follows up).
 */
class RegistrationConfirmation extends Mailable
{
    public function __construct(public Registration $registration)
    {
        $this->locale($registration->locale);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->registration->status === RegistrationStatus::Active
            ? __('registration.mail.welcome_subject')
            : __('registration.mail.guardian_subject'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.registration-confirmation');
    }
}
