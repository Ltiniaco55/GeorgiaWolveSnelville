<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Mail\SubscriptionPaymentFailed;
use App\Models\Registration;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription as CashierSubscription;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription;
use Throwable;

/**
 * Renewal charges of the family subscriptions (webhooks invoice.paid and
 * invoice.payment_failed). The invoice and its subscription are read again
 * from Stripe (the webhook body only gives the invoice id), the subscription's
 * metadata leads to its registration, and each invoice is one row of
 * subscription_payments, so a repeated event changes nothing:
 *
 * - paid: the charge is recorded and the registration is up to date (Active)
 *   with its next charge at the end of the period paid. The $0 invoice Stripe
 *   creates with the subscription is skipped: Checkout already charged it.
 * - failed: the registration is PastDue, the reason Stripe gives is recorded
 *   and the family gets one email per failed attempt. Nothing is cancelled:
 *   Stripe retries the charge.
 *
 * An invoice that is not of one of our registrations is logged and ignored.
 * A Stripe error while reading it again is thrown, so the webhook answers 5xx
 * and Stripe sends it again.
 */
class SubscriptionInvoices
{
    public function __construct(private BillingStartCalculator $calculator) {}

    /**
     * Webhook invoice.paid. Returns the recorded payment, or null when nothing
     * changed.
     */
    public function paid(string $invoiceId): ?SubscriptionPayment
    {
        $loaded = $this->load($invoiceId);

        if ($loaded === null) {
            return null;
        }

        [$invoice, $subscription, $registration] = $loaded;

        if ($invoice->status !== Invoice::STATUS_PAID || ($invoice->billing_reason === Invoice::BILLING_REASON_SUBSCRIPTION_CREATE && $invoice->amount_paid === 0)) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $subscription, $registration): ?SubscriptionPayment {
            $registration = Registration::lockForUpdate()->find($registration->id);
            $payment = SubscriptionPayment::where('stripe_invoice_id', $invoice->id)->lockForUpdate()->first();

            if ($payment?->status === SubscriptionPaymentStatus::Paid) {
                return null;
            }

            [, $periodEnd] = $this->period($invoice);

            $payment = SubscriptionPayment::updateOrCreate(['stripe_invoice_id' => $invoice->id], [
                ...$this->invoiceAttributes($invoice, $subscription, $registration),
                'status' => SubscriptionPaymentStatus::Paid,
                'amount' => $invoice->amount_paid,
                'paid_at' => isset($invoice->status_transitions->paid_at) ? CarbonImmutable::createFromTimestamp($invoice->status_transitions->paid_at) : now(),
            ]);

            $nextChargeOn = $periodEnd?->setTimezone($this->calculator->timezone)->startOfDay();

            $registration->update([
                // Up to date once Stripe says so: another invoice may still be unpaid.
                'status' => in_array($subscription->status, [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING], true) && in_array($registration->status, [RegistrationStatus::Active, RegistrationStatus::PastDue], true)
                    ? RegistrationStatus::Active
                    : $registration->status,
                // Events can arrive out of order: an older invoice never moves it back.
                'next_charge_on' => $nextChargeOn !== null && ($registration->next_charge_on === null || $nextChargeOn->greaterThan($registration->next_charge_on))
                    ? $nextChargeOn
                    : $registration->next_charge_on,
            ]);

            $this->syncSubscriptionStatus($subscription);

            return $payment;
        });
    }

    /**
     * Webhook invoice.payment_failed. Returns the payment when this failed
     * attempt was new (and the family was emailed), or null.
     */
    public function failed(string $invoiceId): ?SubscriptionPayment
    {
        $loaded = $this->load($invoiceId);

        if ($loaded === null) {
            return null;
        }

        [$invoice, $subscription, $registration] = $loaded;

        // Paid or voided since the attempt failed (a late or repeated event).
        if ($invoice->status !== Invoice::STATUS_OPEN) {
            return null;
        }

        $payment = DB::transaction(function () use ($invoice, $subscription, $registration): ?SubscriptionPayment {
            $registration = Registration::lockForUpdate()->find($registration->id);
            $payment = SubscriptionPayment::where('stripe_invoice_id', $invoice->id)->lockForUpdate()->first();
            $attempt = (int) $invoice->attempt_count;

            if ($payment?->status === SubscriptionPaymentStatus::Paid || ($payment?->failure_notified_attempt ?? 0) >= $attempt) {
                return null;
            }

            $payment = SubscriptionPayment::updateOrCreate(['stripe_invoice_id' => $invoice->id], [
                ...$this->invoiceAttributes($invoice, $subscription, $registration),
                'status' => SubscriptionPaymentStatus::Failed,
                'amount' => $invoice->amount_due,
                'failure_reason' => $this->failureReason($invoice),
                'failed_at' => now(),
                'failure_notified_attempt' => $attempt,
            ]);

            if (in_array($registration->status, [RegistrationStatus::Active, RegistrationStatus::PastDue], true)) {
                $registration->update(['status' => RegistrationStatus::PastDue]);
            }

            $this->syncSubscriptionStatus($subscription);

            return $payment;
        });

        if ($payment !== null) {
            $this->notifyFailure($registration->refresh(), $payment, (string) $invoice->hosted_invoice_url);
        }

        return $payment;
    }

    /**
     * The invoice, its subscription and its registration, read again from
     * Stripe. Null (logged) when the invoice is not of one of our registrations.
     *
     * @return array{Invoice, Subscription, Registration}|null
     *
     * @throws ApiErrorException When Stripe cannot be read now (the webhook is retried).
     */
    private function load(string $invoiceId): ?array
    {
        $invoice = $this->retrieve(fn () => Cashier::stripe()->invoices->retrieve($invoiceId, ['expand' => ['payments.data.payment.payment_intent']]));
        $subscriptionId = $invoice?->parent?->subscription_details?->subscription ?? null;
        $subscriptionId = is_object($subscriptionId) ? $subscriptionId->id : $subscriptionId;

        $subscription = is_string($subscriptionId)
            ? $this->retrieve(fn () => Cashier::stripe()->subscriptions->retrieve($subscriptionId))
            : null;

        $reference = $subscription?->metadata['registration'] ?? null;
        $registration = is_string($reference) ? Registration::with('family')->where('reference', $reference)->first() : null;

        if ($invoice === null || $subscription === null || $registration === null || $registration->family?->stripe_id !== $invoice->customer) {
            Log::error('Stripe invoice webhook for a subscription that is not one of our registrations', [
                'invoice' => $invoiceId,
                'subscription' => $subscriptionId,
                'customer' => $invoice?->customer,
            ]);

            return null;
        }

        return [$invoice, $subscription, $registration];
    }

    /**
     * A Stripe object, or null if it does not exist (404). Any other Stripe
     * error (network, rate limit, Stripe down) is thrown.
     *
     * @template T
     *
     * @param  callable(): T  $request
     * @return T|null
     */
    private function retrieve(callable $request): mixed
    {
        try {
            return $request();
        } catch (InvalidRequestException $exception) {
            if ($exception->getHttpStatus() === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceAttributes(Invoice $invoice, Subscription $subscription, Registration $registration): array
    {
        [$periodStart, $periodEnd] = $this->period($invoice);

        return [
            'family_id' => $registration->family_id,
            'registration_id' => $registration->id,
            'stripe_subscription_id' => $subscription->id,
            'currency' => $invoice->currency,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'attempt_count' => (int) $invoice->attempt_count,
        ];
    }

    /**
     * The period the invoice charges: that of its subscription line (the
     * invoice's own period_start/end are those of the previous period).
     *
     * @return array{CarbonImmutable|null, CarbonImmutable|null}
     */
    private function period(Invoice $invoice): array
    {
        foreach ($invoice->lines->data ?? [] as $line) {
            if (isset($line->period->start, $line->period->end)) {
                return [CarbonImmutable::createFromTimestamp($line->period->start), CarbonImmutable::createFromTimestamp($line->period->end)];
            }
        }

        return [null, null];
    }

    /**
     * What Stripe says about the last failed payment of the invoice, such as
     * "Your card was declined. (insufficient_funds)".
     */
    private function failureReason(Invoice $invoice): ?string
    {
        $error = null;

        foreach ($invoice->payments->data ?? [] as $invoicePayment) {
            $paymentIntent = $invoicePayment->payment->payment_intent ?? null;

            if (is_object($paymentIntent) && $paymentIntent->last_payment_error !== null) {
                $error = $paymentIntent->last_payment_error;
            }
        }

        $error ??= $invoice->last_finalization_error ?? null;

        if ($error === null) {
            return null;
        }

        $code = $error->decline_code ?? $error->code ?? null;

        return mb_substr(trim(($error->message ?? '').($code ? " ({$code})" : '')), 0, 500) ?: null;
    }

    /**
     * Cashier keeps the subscription's Stripe status; it is set from the
     * subscription just read.
     */
    private function syncSubscriptionStatus(Subscription $subscription): void
    {
        CashierSubscription::where('stripe_id', $subscription->id)->update(['stripe_status' => $subscription->status]);
    }

    private function notifyFailure(Registration $registration, SubscriptionPayment $payment, string $invoiceUrl): void
    {
        try {
            Mail::to($registration->guardian_email)->send(new SubscriptionPaymentFailed($registration, $payment, $invoiceUrl));
        } catch (Throwable $exception) {
            Log::error('Failed payment email could not be sent', ['reference' => $registration->reference, 'invoice' => $payment->stripe_invoice_id, 'exception' => $exception->getMessage()]);
        }
    }
}
