<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Mail\RegistrationConfirmation;
use App\Models\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Checkout;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Throwable;

/**
 * Payment of a paid registration (monthly or annual plan) with Stripe Checkout.
 *
 * Checkout only charges what is due today (the first period if the family
 * joins by the cut-off day, and the uniforms) and saves the card; when Stripe
 * confirms it (webhook checkout.session.completed), the family's subscription
 * is created with its billing cycle anchored on the 1st given by the day-15
 * rule and no proration. It is not created inside Checkout because Checkout
 * cannot combine an anchor without proration with one-time charges, and its
 * trials need 48 hours (not enough at the end of a month).
 */
class RegistrationCheckout
{
    /**
     * Cashier's name for the family's subscription.
     */
    public const SUBSCRIPTION_TYPE = 'default';

    public function __construct(private BillingStartCalculator $calculator) {}

    /**
     * Starts a Checkout Session for the registration and returns its URL.
     */
    public function start(Registration $registration): string
    {
        $registration->loadMissing(['family', 'players']);

        $session = Checkout::create(
            $registration->family,
            $this->sessionParameters($registration, $this->calculator->today()),
            [
                'preferred_locales' => [$registration->locale],
                'address' => [
                    'line1' => $registration->address_street,
                    'city' => $registration->address_city,
                    'state' => $registration->address_state,
                    'postal_code' => $registration->address_zip,
                    'country' => 'US',
                ],
            ],
        )->asStripeCheckoutSession();

        $registration->update([
            'stripe_checkout_session_id' => $session->id,
            'next_charge_on' => $session->metadata['next_charge_on'],
        ]);

        return $session->url;
    }

    /**
     * The Checkout Session parameters (no call to Stripe). Payment mode when
     * something is due today, setup mode (card only) otherwise. The day-15 rule
     * is applied on $joinDate and the next charge travels in the metadata, so a
     * payment finished after midnight keeps the date the family was shown.
     *
     * @return array<string, mixed>
     */
    public function sessionParameters(Registration $registration, CarbonImmutable $joinDate): array
    {
        $plan = $registration->type;
        $start = $this->calculator->forPlan($plan, $joinDate);
        $players = $registration->players->whereNull('withdrawn_at');
        $playerCount = $players->count();
        $uniformCount = $players->where('needs_uniform', true)->count();
        $locale = $registration->locale;

        $metadata = [
            'registration' => $registration->reference,
            'next_charge_on' => $start['next_charge_on']->toDateString(),
        ];

        $lineItems = [];

        if ($start['due_today'] > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => config('billing.currency'),
                    'product' => config("billing.stripe_products.{$plan->value}"),
                    'unit_amount' => $start['due_today'],
                ],
                'quantity' => $playerCount,
            ];
        }

        if ($uniformCount > 0) {
            $lineItems[] = ['price' => config('billing.stripe_prices.uniform'), 'quantity' => $uniformCount];
        }

        // Always USD: the session's currency is fixed and Adaptive Pricing (local
        // currency by the customer's location) is off, whatever the browser says.
        $parameters = [
            'currency' => config('billing.currency'),
            'client_reference_id' => $registration->reference,
            'locale' => $locale,
            'metadata' => $metadata,
            'success_url' => Localization::route('register_success', [], $locale).'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => self::cancelledUrl($registration),
            'expires_at' => $this->expiresAt($start['next_charge_on'])->getTimestamp(),
            'custom_text' => [
                'submit' => ['message' => __('registration.checkout.next_charge', [
                    'amount' => HomePricing::money($registration->nextChargeAmount()),
                    'date' => $start['next_charge_on']->locale($locale)->translatedFormat(__('registration.checkout.date_format', [], $locale)),
                    'plan' => __("registration.mail.types.{$plan->value}", [], $locale),
                ], $locale)],
            ],
        ];

        if ($lineItems === []) {
            return [
                ...$parameters,
                'mode' => Session::MODE_SETUP,
                'setup_intent_data' => ['metadata' => $metadata],
            ];
        }

        return [
            ...$parameters,
            'mode' => Session::MODE_PAYMENT,
            'adaptive_pricing' => ['enabled' => false],
            'line_items' => $lineItems,
            'payment_intent_data' => [
                'setup_future_usage' => 'off_session',
                'metadata' => $metadata,
            ],
        ];
    }

    /**
     * Webhook checkout.session.completed. The session is read again from Stripe
     * (the webhook body is never trusted), and the registration is locked and
     * only completed once: Stripe may deliver the same event more than once.
     * Returns the registration when it was activated now.
     */
    public function complete(string $sessionId): ?Registration
    {
        $session = Cashier::stripe()->checkout->sessions->retrieve($sessionId, ['expand' => ['payment_intent', 'setup_intent']]);
        $reference = $session->metadata['registration'] ?? null;

        if ($session->status !== Session::STATUS_COMPLETE || $reference === null) {
            return null;
        }

        $registration = DB::transaction(function () use ($session, $reference): ?Registration {
            $registration = Registration::where('reference', $reference)->lockForUpdate()->first();

            if ($registration === null || $registration->status !== RegistrationStatus::Pending || ! $registration->type->isPaid()) {
                return null;
            }

            $family = $registration->family;

            if ($family->subscribed(self::SUBSCRIPTION_TYPE)) {
                // Two Checkouts of the same family paid at once: the club sorts it out.
                Log::error('Paid registration of a family that already has a subscription', ['reference' => $reference, 'session' => $session->id]);

                return null;
            }

            $paymentMethod = $session->payment_intent->payment_method ?? $session->setup_intent->payment_method ?? null;
            $nextChargeOn = CarbonImmutable::parse($session->metadata['next_charge_on'], $this->calculator->timezone)->startOfDay();

            $subscription = $family->newSubscription(self::SUBSCRIPTION_TYPE, config("billing.stripe_prices.{$registration->type->value}"))
                ->quantity($registration->players()->active()->count())
                ->withMetadata(['registration' => $reference]);

            // Finished after the 1st had already begun (a Checkout opened just before
            // midnight on the last day): it starts now, which is still the 1st.
            if ($nextChargeOn->isFuture()) {
                $subscription->anchorBillingCycleOn($nextChargeOn)->noProrate();
            }

            $subscription->create(is_string($paymentMethod) ? $paymentMethod : $paymentMethod?->id);

            $registration->update([
                'status' => RegistrationStatus::Active,
                'stripe_checkout_session_id' => $session->id,
                'next_charge_on' => $nextChargeOn,
                'activated_at' => now(),
            ]);

            return $registration;
        });

        if ($registration !== null) {
            $this->sendWelcome($registration);
        }

        return $registration;
    }

    /**
     * A finished Checkout Session, for the "payment completed" page: its
     * registration and what was charged today (in cents). Null when the id is
     * not a completed session of a registration.
     *
     * @return array{registration: Registration, amount_paid: int}|null
     */
    public function paidSession(string $sessionId): ?array
    {
        if (! str_starts_with($sessionId, 'cs_')) {
            return null;
        }

        try {
            $session = Cashier::stripe()->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException) {
            return null;
        }

        $registration = $session->status === Session::STATUS_COMPLETE && $session->client_reference_id !== null
            ? Registration::with('players')->where('reference', $session->client_reference_id)->first()
            : null;

        return $registration === null ? null : ['registration' => $registration, 'amount_paid' => (int) $session->amount_total];
    }

    /**
     * Page shown when the family leaves Checkout without paying: from it, it can
     * pay the same registration again (signed, no personal data in the URL).
     */
    public static function cancelledUrl(Registration $registration): string
    {
        return URL::temporarySignedRoute("{$registration->locale}.register_cancelled", now()->addDays(7), ['registration' => $registration->reference]);
    }

    /**
     * Starts a new Checkout for a registration that was not paid (signed link).
     */
    public static function retryUrl(Registration $registration): string
    {
        return URL::temporarySignedRoute("{$registration->locale}.register_pay", now()->addDays(7), ['registration' => $registration->reference]);
    }

    /**
     * Sessions last at most 24 hours. One that only saves the card must not be
     * finished well after the 1st it anchors on, but Stripe needs 30 minutes.
     */
    private function expiresAt(CarbonImmutable $nextChargeOn): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        return $nextChargeOn->min($now->addHours(23))->max($now->addMinutes(31));
    }

    private function sendWelcome(Registration $registration): void
    {
        try {
            Mail::to($registration->guardian_email)->send(new RegistrationConfirmation($registration->load('players')));
        } catch (Throwable $exception) {
            Log::error('Welcome email could not be sent', ['reference' => $registration->reference, 'exception' => $exception->getMessage()]);
        }
    }
}
