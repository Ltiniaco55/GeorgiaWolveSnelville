<?php

use App\Enums\RegistrationStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Mail\SubscriptionPaymentFailed;
use App\Models\Registration;
use App\Models\RegistrationPlayer;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Renewal charges of the family subscriptions: webhooks invoice.paid and
 * invoice.payment_failed. The body only gives the invoice id; the invoice and
 * the subscription come from Stripe (faked, tests/Fakes/FakeStripe).
 */
beforeEach(function () {
    Mail::fake();
    config(['club.email' => 'club@example.com', 'club.phone' => null]);
    test()->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'America/New_York'));
});

/**
 * An active monthly registration of two players, with its family subscription
 * sub_123 of customer cus_123.
 */
function subscribedRegistration(string $locale = 'en', RegistrationStatus $status = RegistrationStatus::Active): Registration
{
    $registration = Registration::factory()->state(['locale' => $locale, 'status' => $status, 'next_charge_on' => '2026-12-01', 'activated_at' => now()])->create();
    RegistrationPlayer::factory()->for($registration)->count(2)->create();
    $registration->family->forceFill(['stripe_id' => 'cus_123'])->save();
    $registration->family->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_123', 'stripe_status' => 'active', 'stripe_price' => 'price_monthly', 'quantity' => 2]);

    return $registration;
}

/**
 * What Stripe returns for in_123 and its subscription sub_123.
 *
 * @param  array<string, mixed>  $invoice
 * @param  array<string, mixed>  $subscription
 */
function fakeInvoice(Registration $registration, array $invoice = [], array $subscription = []): void
{
    test()->stripe
        ->on('GET', '/v1/invoices/in_123', [
            'id' => 'in_123',
            'object' => 'invoice',
            'customer' => 'cus_123',
            'status' => 'paid',
            'billing_reason' => 'subscription_cycle',
            'amount_due' => 20_000,
            'amount_paid' => 20_000,
            'currency' => 'usd',
            'attempt_count' => 1,
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/acct_test/in_123',
            'status_transitions' => ['paid_at' => CarbonImmutable::parse('2026-12-01 08:00', 'America/New_York')->getTimestamp()],
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_123', 'metadata' => []]],
            'lines' => ['object' => 'list', 'data' => [[
                'id' => 'il_123',
                'object' => 'line_item',
                'period' => [
                    'start' => CarbonImmutable::parse('2026-12-01 00:00', 'America/New_York')->getTimestamp(),
                    'end' => CarbonImmutable::parse('2027-01-01 00:00', 'America/New_York')->getTimestamp(),
                ],
            ]]],
            'payments' => ['object' => 'list', 'data' => []],
            ...$invoice,
        ])
        ->on('GET', '/v1/subscriptions/sub_123', [
            'id' => 'sub_123',
            'object' => 'subscription',
            'customer' => 'cus_123',
            'status' => 'active',
            'metadata' => ['registration' => $registration->reference],
            ...$subscription,
        ]);
}

/**
 * A failed attempt: the invoice stays open and its payment intent carries the reason.
 *
 * @return array<string, mixed>
 */
function failedInvoice(int $attempt = 1): array
{
    return [
        'status' => 'open',
        'amount_paid' => 0,
        'attempt_count' => $attempt,
        'status_transitions' => ['paid_at' => null],
        'payments' => ['object' => 'list', 'data' => [[
            'id' => 'inpay_123',
            'object' => 'invoice_payment',
            'payment' => ['type' => 'payment_intent', 'payment_intent' => [
                'id' => 'pi_123',
                'object' => 'payment_intent',
                'last_payment_error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card has insufficient funds.'],
            ]],
        ]]],
    ];
}

/**
 * The webhook body: whatever it says, only the invoice id is used.
 *
 * @return array<string, mixed>
 */
function invoiceWebhook(string $type, string $eventId = 'evt_123'): array
{
    return [
        'id' => $eventId,
        'type' => $type,
        'data' => ['object' => ['id' => 'in_123', 'object' => 'invoice', 'status' => 'paid', 'amount_paid' => 999_999]],
    ];
}

test('a paid renewal is recorded once with its amount, date and period, and the registration is up to date', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();

    $payment = SubscriptionPayment::sole();

    expect($payment->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($payment->amount)->toBe(20_000)
        ->and($payment->currency)->toBe('usd')
        ->and($payment->registration_id)->toBe($registration->id)
        ->and($payment->family_id)->toBe($registration->family_id)
        ->and($payment->stripe_subscription_id)->toBe('sub_123')
        ->and($payment->paid_at->equalTo(CarbonImmutable::parse('2026-12-01 08:00', 'America/New_York')))->toBeTrue()
        ->and($payment->period_start->equalTo(CarbonImmutable::parse('2026-12-01 00:00', 'America/New_York')))->toBeTrue()
        ->and($payment->period_end->equalTo(CarbonImmutable::parse('2027-01-01 00:00', 'America/New_York')))->toBeTrue();

    $registration->refresh();

    expect($registration->status)->toBe(RegistrationStatus::Active)
        ->and($registration->next_charge_on->toDateString())->toBe('2027-01-01');

    Mail::assertNothingSent();
});

test('the $0 invoice created with the subscription is not counted: Checkout already charged it', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration, ['billing_reason' => 'subscription_create', 'amount_due' => 0, 'amount_paid' => 0]);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();

    expect(SubscriptionPayment::count())->toBe(0)
        ->and($registration->refresh()->next_charge_on->toDateString())->toBe('2026-12-01');
});

test('the webhook body is not trusted: an invoice that Stripe says is not paid records nothing', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration, failedInvoice());

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();

    expect(SubscriptionPayment::count())->toBe(0);
});

test('a failed charge leaves the registration past due, records the reason and emails the family in its language', function () {
    $registration = subscribedRegistration('es');
    fakeInvoice($registration, failedInvoice(), ['status' => 'past_due']);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed'))->assertOk();

    $payment = SubscriptionPayment::sole();

    expect($payment->status)->toBe(SubscriptionPaymentStatus::Failed)
        ->and($payment->amount)->toBe(20_000)
        ->and($payment->attempt_count)->toBe(1)
        ->and($payment->failure_reason)->toBe('Your card has insufficient funds. (insufficient_funds)')
        ->and($registration->refresh()->status)->toBe(RegistrationStatus::PastDue)
        ->and($registration->family->subscription('default')->stripe_status)->toBe('past_due');

    // Nothing is cancelled: Stripe retries.
    expect(collect($this->stripe->requests)->where('method', '!=', 'GET'))->toBeEmpty();

    Mail::assertSent(SubscriptionPaymentFailed::class, function (SubscriptionPaymentFailed $mail) use ($registration): bool {
        $html = $mail->render();

        return $mail->hasTo($registration->guardian_email)
            && $mail->locale === 'es'
            && $mail->withLocale('es', fn (): string => $mail->envelope()->subject) === 'No pudimos cobrar tu plan mensual · Georgia Wolves'
            && str_contains($html, 'Intentamos cobrar $200 de tu plan mensual')
            && str_contains($html, 'https://invoice.stripe.com/i/acct_test/in_123')
            && str_contains($html, 'club@example.com');
    });
});

test('one email per failed attempt: a repeated event sends nothing, a new attempt sends another', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration, failedInvoice(1), ['status' => 'past_due']);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed', 'evt_1'))->assertOk();
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed', 'evt_1'))->assertOk();

    Mail::assertSent(SubscriptionPaymentFailed::class, 1);

    fakeInvoice($registration, failedInvoice(2), ['status' => 'past_due']);
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed', 'evt_2'))->assertOk();
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed', 'evt_2'))->assertOk();

    Mail::assertSent(SubscriptionPaymentFailed::class, 2);
    Mail::assertSent(SubscriptionPaymentFailed::class, fn (SubscriptionPaymentFailed $mail): bool => str_contains($mail->render(), 'We tried to charge $200 for your monthly plan'));

    expect(SubscriptionPayment::sole()->attempt_count)->toBe(2);
});

test('paying after a failed attempt makes the registration active again', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration, failedInvoice(), ['status' => 'past_due']);
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed'))->assertOk();

    fakeInvoice($registration, ['attempt_count' => 2]);
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();

    $payment = SubscriptionPayment::sole();

    expect($payment->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($payment->failure_reason)->toBe('Your card has insufficient funds. (insufficient_funds)')
        ->and($registration->refresh()->status)->toBe(RegistrationStatus::Active)
        ->and($registration->family->subscription('default')->stripe_status)->toBe('active');
});

test('a late failure of an invoice that is already paid changes nothing', function () {
    $registration = subscribedRegistration();
    fakeInvoice($registration);
    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertOk();

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed'))->assertOk();

    expect(SubscriptionPayment::sole()->status)->toBe(SubscriptionPaymentStatus::Paid)
        ->and($registration->refresh()->status)->toBe(RegistrationStatus::Active);
    Mail::assertNothingSent();
});

test('an invoice of a subscription that is not one of our registrations is logged and answered with 200', function (Closure $stripe) {
    Log::spy();
    $registration = subscribedRegistration();
    $stripe($registration);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed'))->assertOk();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'not one of our registrations'))->once();
    expect(SubscriptionPayment::count())->toBe(0)
        ->and($registration->refresh()->status)->toBe(RegistrationStatus::Active);
    Mail::assertNothingSent();
})->with([
    'no registration in its metadata' => [fn (Registration $registration) => fakeInvoice($registration, failedInvoice(), ['metadata' => []])],
    'a registration of another customer' => [fn (Registration $registration) => fakeInvoice($registration, ['customer' => 'cus_other', ...failedInvoice()])],
    'an invoice that does not exist' => [fn () => test()->stripe->onError('GET', '/v1/invoices/in_123', 404)],
]);

test('a temporary Stripe error answers 5xx so Stripe sends the webhook again', function (Closure $stripe) {
    $registration = subscribedRegistration();
    fakeInvoice($registration, failedInvoice());
    $stripe();

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.payment_failed'))->assertServerError();

    expect(SubscriptionPayment::count())->toBe(0)
        ->and($registration->refresh()->status)->toBe(RegistrationStatus::Active);
    Mail::assertNothingSent();
})->with([
    'reading the invoice' => [fn () => test()->stripe->onError('GET', '/v1/invoices/in_123', 500, 'api_error')],
    'reading the subscription' => [fn () => test()->stripe->onError('GET', '/v1/subscriptions/sub_123', 429, 'rate_limit_error')],
]);

test('with a webhook secret, only requests signed by Stripe are accepted', function () {
    config(['cashier.webhook.secret' => 'whsec_test_secret']);
    $registration = subscribedRegistration();
    fakeInvoice($registration);
    $payload = json_encode(invoiceWebhook('invoice.paid'));

    $this->call('POST', '/stripe/webhook', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=forged'], content: $payload)
        ->assertForbidden();

    expect(SubscriptionPayment::count())->toBe(0);

    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test_secret');

    $this->call('POST', '/stripe/webhook', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}"], content: $payload)
        ->assertOk();

    expect(SubscriptionPayment::count())->toBe(1);
});

test('outside local and the tests, webhooks are rejected while there is no webhook secret', function () {
    Log::spy();
    app()->detectEnvironment(fn (): string => 'production');
    $registration = subscribedRegistration();
    fakeInvoice($registration);

    $this->postJson('/stripe/webhook', invoiceWebhook('invoice.paid'))->assertServiceUnavailable();

    expect(SubscriptionPayment::count())->toBe(0);
    Log::shouldHaveReceived('critical')->once();
});
