<?php

use App\Enums\RegistrationStatus;
use App\Mail\RegistrationConfirmation;
use App\Mail\RegistrationSubmitted;
use App\Models\Family;
use App\Models\Registration;
use App\Models\RegistrationPlayer;
use App\Support\RegistrationCheckout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Paid registrations with Stripe Checkout: what Checkout charges today, the
 * webhook that creates the family subscription on the 1st, and the pages the
 * family comes back to. Stripe is faked (tests/Fakes/FakeStripe).
 */
beforeEach(function () {
    Mail::fake();
    config(['club.registrations_email' => 'club@example.com', 'club.season_end_year' => 2027]);
});

function joinOn(string $date): void
{
    test()->travelTo(CarbonImmutable::parse("{$date} 10:00", 'America/New_York'));
}

/**
 * A pending registration with two players, the first one needing a uniform.
 */
function paidRegistration(string $plan = 'monthly', string $locale = 'en'): Registration
{
    $registration = Registration::factory()->state(['type' => $plan, 'locale' => $locale])->create();
    RegistrationPlayer::factory()->for($registration)->create(['first_name' => 'Mateo', 'category' => 'U10', 'needs_uniform' => true, 'shirt_size' => 'YM']);
    RegistrationPlayer::factory()->for($registration)->create(['first_name' => 'Lucía', 'category' => 'U8', 'needs_uniform' => false]);

    return $registration->load(['family', 'players']);
}

/**
 * Stripe answers for starting a Checkout: the customer (new or existing) and
 * the session.
 */
function fakeCheckoutStart(): void
{
    test()->stripe
        ->on('POST', '/v1/customers', ['id' => 'cus_123', 'object' => 'customer'])
        ->on('GET', '/v1/customers/cus_123', ['id' => 'cus_123', 'object' => 'customer'])
        ->on('POST', '/v1/checkout/sessions', fn (array $params): array => [
            'id' => 'cs_test_123',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
            'metadata' => $params['metadata'],
        ]);
}

/**
 * Stripe answers for completing a Checkout: the finished session and what
 * Cashier needs to create the subscription with its card.
 *
 * @param  array<string, mixed>  $session
 */
function fakeCheckoutCompleted(Registration $registration, array $session = []): void
{
    test()->stripe
        ->on('GET', '/v1/checkout/sessions/cs_test_123', [
            'id' => 'cs_test_123',
            'object' => 'checkout.session',
            'status' => 'complete',
            'client_reference_id' => $registration->reference,
            'amount_total' => 28_000,
            'metadata' => ['registration' => $registration->reference, 'next_charge_on' => '2026-12-01'],
            'payment_intent' => ['id' => 'pi_123', 'object' => 'payment_intent', 'payment_method' => 'pm_123'],
            'setup_intent' => null,
            ...$session,
        ])
        ->on('GET', '/v1/customers/cus_123', ['id' => 'cus_123', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => null]])
        ->on('GET', '/v1/payment_methods/pm_123', ['id' => 'pm_123', 'object' => 'payment_method', 'customer' => 'cus_123', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']])
        ->on('POST', '/v1/customers/cus_123', ['id' => 'cus_123', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => 'pm_123']])
        ->on('POST', '/v1/subscriptions', fn (array $params): array => [
            'id' => 'sub_123',
            'object' => 'subscription',
            'status' => 'active',
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_123',
                'object' => 'subscription_item',
                'quantity' => $params['items'][0]['quantity'],
                'price' => ['id' => $params['items'][0]['price'], 'object' => 'price', 'product' => 'gw_monthly'],
            ]]],
        ]);
}

function checkoutCompletedWebhook(): array
{
    return [
        'id' => 'evt_123',
        'type' => 'checkout.session.completed',
        'data' => ['object' => ['id' => 'cs_test_123', 'object' => 'checkout.session', 'metadata' => ['registration' => 'any']]],
    ];
}

test('joining the monthly plan by the 15th pays the month and the uniforms now and saves the card', function () {
    joinOn('2026-11-10');
    $registration = paidRegistration('monthly', 'es');

    $parameters = app(RegistrationCheckout::class)->sessionParameters($registration, CarbonImmutable::now('America/New_York'));

    expect($parameters['mode'])->toBe('payment')
        ->and($parameters['line_items'])->toBe([
            ['price_data' => ['currency' => 'usd', 'product' => 'gw_monthly', 'unit_amount' => 10_000], 'quantity' => 2],
            ['price' => 'price_uniform', 'quantity' => 1],
        ])
        ->and($parameters['payment_intent_data']['setup_future_usage'])->toBe('off_session')
        ->and($parameters['metadata'])->toBe(['registration' => $registration->reference, 'next_charge_on' => '2026-12-01'])
        ->and($parameters['client_reference_id'])->toBe($registration->reference)
        ->and($parameters['locale'])->toBe('es')
        ->and($parameters['success_url'])->toEndWith('/es/inscripcion/completada?session_id={CHECKOUT_SESSION_ID}')
        ->and($parameters['cancel_url'])->toContain('/es/inscripcion/cancelada?')
        ->and($parameters['custom_text']['submit']['message'])->toBe('Plan mensual: próximo cobro de $200 el 1 de diciembre de 2026; después se renueva automáticamente.');
});

test('joining after the 15th without uniforms only saves the card', function () {
    joinOn('2026-11-24');
    $registration = paidRegistration('annual');
    $registration->players->each->update(['needs_uniform' => false]);

    $parameters = app(RegistrationCheckout::class)->sessionParameters($registration->load('players'), CarbonImmutable::now('America/New_York'));

    expect($parameters['mode'])->toBe('setup')
        ->and($parameters)->not->toHaveKey('line_items')
        ->and($parameters['metadata']['next_charge_on'])->toBe('2026-12-01')
        ->and($parameters['custom_text']['submit']['message'])->toBe('Annual plan: next charge of $2,000 on December 1, 2026, then it renews automatically.');
});

test('Checkout always charges in USD, whatever the family language or location', function (string $date, string $mode) {
    joinOn($date);
    $registration = paidRegistration('monthly', 'es');

    if ($mode === 'setup') {
        $registration->players->each->update(['needs_uniform' => false]);
        $registration->load('players');
    }

    $parameters = app(RegistrationCheckout::class)->sessionParameters($registration, CarbonImmutable::now('America/New_York'));

    expect($parameters['mode'])->toBe($mode)
        ->and($parameters['currency'])->toBe('usd');

    if ($mode === 'payment') {
        expect($parameters['adaptive_pricing'])->toBe(['enabled' => false]);
    }
})->with(['paying now' => ['2026-11-10', 'payment'], 'card only' => ['2026-11-24', 'setup']]);

test('joining the annual plan by the 15th pays the year now and renews 12 months later', function () {
    joinOn('2026-11-15');
    $registration = paidRegistration('annual');

    $parameters = app(RegistrationCheckout::class)->sessionParameters($registration, CarbonImmutable::now('America/New_York'));

    expect($parameters['line_items'][0])->toBe(['price_data' => ['currency' => 'usd', 'product' => 'gw_annual', 'unit_amount' => 100_000], 'quantity' => 2])
        ->and($parameters['metadata']['next_charge_on'])->toBe('2027-11-01');
});

test('a paid registration goes to Stripe Checkout and the family is emailed once it pays', function () {
    joinOn('2026-11-10');
    fakeCheckoutStart();

    $this->post('/register', registrationData(overrides: ['plan' => 'monthly']), ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://checkout.stripe.com/c/pay/cs_test_123');

    $registration = Registration::sole();

    expect($registration->status)->toBe(RegistrationStatus::Pending)
        ->and($registration->stripe_checkout_session_id)->toBe('cs_test_123')
        ->and($registration->next_charge_on->toDateString())->toBe('2026-12-01')
        ->and($registration->family->stripe_id)->toBe('cus_123')
        ->and($this->stripe->sent('POST', '/v1/customers')[0])->toMatchArray(['email' => 'ana@example.com', 'name' => 'Ana García', 'preferred_locales' => ['en']]);

    Mail::assertSent(RegistrationSubmitted::class);
    Mail::assertNotSent(RegistrationConfirmation::class);
});

test('if Stripe fails the registration is kept and the family gets the confirmation', function () {
    joinOn('2026-11-10');

    $this->post('/register', registrationData())->assertRedirect('/register/success');

    expect(Registration::sole()->status)->toBe(RegistrationStatus::Pending);
    Mail::assertSent(RegistrationConfirmation::class);
});

test('a family that already has a subscription is never sent to Checkout from the public form', function () {
    joinOn('2026-11-10');
    $family = Family::factory()->create(['email' => 'ana@example.com', 'stripe_id' => 'cus_123']);
    $family->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_old', 'stripe_status' => 'active', 'stripe_price' => 'price_monthly', 'quantity' => 1]);

    $this->post('/register', registrationData())->assertRedirect('/register/success');

    expect($this->stripe->requests)->toBe([]);
    Mail::assertSent(RegistrationConfirmation::class);
});

test('the completed Checkout webhook creates the subscription on the 1st and activates the registration once', function () {
    joinOn('2026-11-10');
    $registration = paidRegistration();
    $registration->family->forceFill(['stripe_id' => 'cus_123'])->save();
    fakeCheckoutCompleted($registration);

    $this->postJson('/stripe/webhook', checkoutCompletedWebhook())->assertOk();
    $this->postJson('/stripe/webhook', checkoutCompletedWebhook())->assertOk();

    $subscriptions = $this->stripe->sent('POST', '/v1/subscriptions');

    expect($subscriptions)->toHaveCount(1)
        ->and($subscriptions[0]['items'][0])->toMatchArray(['price' => 'price_monthly', 'quantity' => 2])
        ->and($subscriptions[0]['billing_cycle_anchor'])->toBe(CarbonImmutable::parse('2026-12-01 00:00', 'America/New_York')->getTimestamp())
        ->and($subscriptions[0]['proration_behavior'])->toBe('none')
        ->and($subscriptions[0]['metadata'])->toBe(['registration' => $registration->reference]);

    $registration->refresh();

    expect($registration->status)->toBe(RegistrationStatus::Active)
        ->and($registration->activated_at)->not->toBeNull()
        ->and($registration->family->subscribed('default'))->toBeTrue()
        ->and($registration->family->subscription('default')->quantity)->toBe(2);

    Mail::assertSent(RegistrationConfirmation::class, 1);
    Mail::assertSent(RegistrationConfirmation::class, fn (RegistrationConfirmation $mail): bool => $mail->hasTo($registration->guardian_email)
        && str_contains($mail->render(), 'The next charge is $200 on December 1, 2026'));
});

test('a Checkout that only saved the card uses the card of its setup intent', function () {
    joinOn('2026-11-24');
    $registration = paidRegistration();
    $registration->family->forceFill(['stripe_id' => 'cus_123'])->save();
    fakeCheckoutCompleted($registration, [
        'amount_total' => 0,
        'payment_intent' => null,
        'setup_intent' => ['id' => 'seti_123', 'object' => 'setup_intent', 'payment_method' => 'pm_123'],
    ]);

    $this->postJson('/stripe/webhook', checkoutCompletedWebhook())->assertOk();

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Active)
        ->and($this->stripe->sent('POST', '/v1/customers/cus_123')[0]['invoice_settings'])->toBe(['default_payment_method' => 'pm_123']);
});

test('the webhook ignores a Checkout that is not complete, whatever its body says', function () {
    $registration = paidRegistration();
    fakeCheckoutCompleted($registration, ['status' => 'open']);

    $this->postJson('/stripe/webhook', checkoutCompletedWebhook())->assertOk();

    expect($registration->refresh()->status)->toBe(RegistrationStatus::Pending)
        ->and($this->stripe->sent('POST', '/v1/subscriptions'))->toBe([]);
    Mail::assertNothingSent();
});

test('back from Stripe, the success page shows what was paid and the next charge', function () {
    joinOn('2026-11-10');
    $registration = paidRegistration();
    $registration->update(['next_charge_on' => '2026-12-01']);
    fakeCheckoutCompleted($registration);

    $this->get('/register/success?session_id=cs_test_123')
        ->assertInertia(fn (Assert $page) => $page
            ->component('RegistrationReceived')
            ->where('summary.state', 'paid')
            ->where('summary.paidToday', '$280')
            ->where('summary.nextCharge', 'December 1, 2026')
            ->where('summary.players', [['name' => 'Mateo', 'category' => 'U10'], ['name' => 'Lucía', 'category' => 'U8']]));

    $this->get('/register/success?session_id=cs_unknown')
        ->assertInertia(fn (Assert $page) => $page->where('summary', null));
});

test('leaving Checkout shows that nothing was charged and lets the family pay the same registration again', function () {
    joinOn('2026-11-10');
    $registration = paidRegistration();
    $registration->family->forceFill(['stripe_id' => 'cus_123'])->save();
    fakeCheckoutStart();

    $this->get("/register/cancelled?registration={$registration->reference}")->assertForbidden();

    $this->get(RegistrationCheckout::cancelledUrl($registration))
        ->assertInertia(fn (Assert $page) => $page
            ->where('summary.state', 'cancelled')
            ->where('summary.retryUrl', fn (string $url): bool => str_contains($url, "/register/pay/{$registration->reference}?")));

    $this->get(RegistrationCheckout::retryUrl($registration))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');

    $this->get(URL::signedRoute('en.register_pay', ['registration' => $registration->reference]).'x')->assertForbidden();
});

test('a registration that is already paid cannot be sent to Checkout again', function () {
    $registration = paidRegistration();
    $registration->update(['status' => RegistrationStatus::Active]);

    $this->get(RegistrationCheckout::cancelledUrl($registration))
        ->assertInertia(fn (Assert $page) => $page->where('summary.state', 'received')->where('summary.retryUrl', null));

    $this->get(RegistrationCheckout::retryUrl($registration))->assertRedirect('/register/success');

    expect($this->stripe->requests)->toBe([]);
});
