<?php

namespace App\Http\Controllers;

use App\Enums\GuardianRelationship;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Http\Requests\StoreRegistrationRequest;
use App\Mail\RegistrationConfirmation;
use App\Mail\RegistrationSubmitted;
use App\Models\Family;
use App\Models\Registration;
use App\Support\AgeGroup;
use App\Support\HomePricing;
use App\Support\Localization;
use App\Support\RegistrationCheckout;
use App\Support\TrainingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * The registration templates (docs/design/sitemap.md): /free-training and
 * /register (?plan=monthly|annual). A registration is stored as pending under
 * its family (found by the guardian's email) and the club gets an email.
 *
 * A paid plan then goes to Stripe Checkout (RegistrationCheckout); the webhook
 * activates it and emails the family. A family that already has a subscription
 * is never charged from this public form: it gets the confirmation email and
 * the club takes it from there. A free training gets its confirmation at once.
 */
class RegistrationController extends Controller
{
    public function freeTraining(): Response
    {
        return Inertia::render('Registration', [
            ...$this->commonProps(),
            'type' => RegistrationType::FreeTrial->value,
            'trainingDates' => collect(TrainingCalendar::upcoming())
                ->map(fn (CarbonImmutable $date): array => [
                    'value' => $date->toDateString(),
                    'label' => $date->locale(app()->getLocale())->translatedFormat(__('registration.mail_date_format')),
                ])
                ->all(),
        ]);
    }

    public function register(Request $request, HomePricing $pricing): Response
    {
        $billing = $pricing->toArray();
        $today = $billing['calendar']['days'][$billing['calendar']['today'] - 1];

        return Inertia::render('Registration', [
            ...$this->commonProps(),
            'type' => $request->query('plan') === RegistrationType::Annual->value ? RegistrationType::Annual->value : RegistrationType::Monthly->value,
            'prices' => $billing['prices'],
            'cutoffDay' => $billing['cutoffDay'],
            'joiningToday' => ['dueToday' => $today['dueToday'], 'firstCharge' => $today['firstCharge']],
            'shirtSizes' => StoreRegistrationRequest::SHIRT_SIZES,
        ]);
    }

    public function store(StoreRegistrationRequest $request, AgeGroup $ageGroup, RegistrationCheckout $checkout): HttpResponse
    {
        $type = $request->registrationType();
        $data = $request->validated();
        $now = now();

        $registration = DB::transaction(function () use ($request, $data, $type, $now, $ageGroup): Registration {
            $family = Family::forGuardian($data['guardian']['email'], "{$data['guardian']['first_name']} {$data['guardian']['last_name']}");

            $registration = $family->registrations()->create([
                'reference' => (string) Str::uuid(),
                'type' => $type,
                'status' => RegistrationStatus::Pending,
                'locale' => app()->getLocale(),
                'guardian_first_name' => $data['guardian']['first_name'],
                'guardian_last_name' => $data['guardian']['last_name'],
                'guardian_relationship' => $data['guardian']['relationship'],
                'guardian_email' => $data['guardian']['email'],
                'guardian_phone' => $data['guardian']['phone'],
                'address_street' => $data['address']['street'],
                'address_city' => $data['address']['city'],
                'address_state' => strtoupper($data['address']['state']),
                'address_zip' => $data['address']['zip'],
                'second_guardian_name' => $data['second_guardian']['name'] ?? null,
                'second_guardian_email' => $data['second_guardian']['email'] ?? null,
                'second_guardian_phone' => $data['second_guardian']['phone'] ?? null,
                'emergency_contact_name' => $data['emergency']['name'],
                'emergency_contact_relationship' => $data['emergency']['relationship'],
                'emergency_contact_phone' => $data['emergency']['phone'],
                'preferred_training_date' => $data['preferred_training_date'] ?? null,
                'media_release' => $data['media_release'] === 'yes',
                'marketing_opt_in' => (bool) ($data['marketing_opt_in'] ?? false),
                'signature_name' => $data['signature_name'],
                'liability_waiver_accepted_at' => $now,
                'terms_accepted_at' => $now,
                'refund_policy_accepted_at' => $type->isPaid() ? $now : null,
                'signed_ip' => $request->ip(),
                'signed_user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);

            foreach ($data['players'] as $player) {
                $registration->players()->create([
                    'first_name' => $player['first_name'],
                    'last_name' => $player['last_name'],
                    'date_of_birth' => $player['date_of_birth'],
                    'category' => $ageGroup->forBirthDate(CarbonImmutable::parse($player['date_of_birth'])),
                    'gender' => $player['gender'] ?? null,
                    'needs_uniform' => $type->isPaid() && (bool) ($player['needs_uniform'] ?? false),
                    'shirt_size' => $type->isPaid() && ($player['needs_uniform'] ?? false) ? ($player['shirt_size'] ?? null) : null,
                    'medical_notes' => $player['medical_notes'] ?? null,
                ]);
            }

            return $registration->load('players');
        });

        $this->sendClubEmail($registration);

        if ($type->isPaid() && ! $registration->family->subscribed(RegistrationCheckout::SUBSCRIPTION_TYPE)) {
            try {
                return Inertia::location($checkout->start($registration));
            } catch (Throwable $exception) {
                // Stripe is down or misconfigured: the registration is kept and the club follows up.
                Log::error('Stripe Checkout could not be started', ['reference' => $registration->reference, 'exception' => $exception->getMessage()]);
            }
        }

        $this->sendGuardianEmail($registration);

        return redirect(Localization::pageUrl($type->isPaid() ? 'register_success' : 'free_training_thanks'))
            ->with('registration', $this->summary($registration));
    }

    /**
     * Thank-you page. The summary only exists right after sending (session flash).
     */
    public function received(Request $request): Response
    {
        return Inertia::render('RegistrationReceived', [
            'summary' => $request->session()->get('registration'),
        ]);
    }

    /**
     * Back from Stripe Checkout after paying (?session_id=…, checked with Stripe).
     * What is shown comes from the session; the webhook is what activates the
     * registration. Without a valid session, the generic thank-you page.
     */
    public function paid(Request $request, RegistrationCheckout $checkout): Response
    {
        $paid = is_string($request->query('session_id')) ? $checkout->paidSession($request->query('session_id')) : null;

        if ($paid === null) {
            return $this->received($request);
        }

        return Inertia::render('RegistrationReceived', [
            'summary' => [
                ...$this->summary($paid['registration']),
                'state' => 'paid',
                'paidToday' => $paid['amount_paid'] > 0 ? HomePricing::money($paid['amount_paid']) : null,
                'nextCharge' => $paid['registration']->next_charge_on?->locale(app()->getLocale())->translatedFormat(__('registration.checkout.date_format')),
            ],
        ]);
    }

    /**
     * Left Stripe Checkout without paying (signed link): nothing was charged and
     * the registration can be paid again without filling in the form.
     */
    public function cancelled(Request $request): Response
    {
        $registration = Registration::with('players')->where('reference', (string) $request->query('registration'))->firstOrFail();
        $canRetry = $registration->type->isPaid() && $registration->status === RegistrationStatus::Pending;

        return Inertia::render('RegistrationReceived', [
            'summary' => [
                ...$this->summary($registration),
                'state' => $canRetry ? 'cancelled' : 'received',
                'retryUrl' => $canRetry ? RegistrationCheckout::retryUrl($registration) : null,
            ],
        ]);
    }

    /**
     * Pay a pending registration again (signed link from the cancelled page): a
     * new Checkout Session. Paid ones, and families that already have a
     * subscription, go to the thank-you page instead.
     */
    public function pay(string $registration, RegistrationCheckout $checkout): HttpResponse
    {
        $registration = Registration::with(['family', 'players'])->where('reference', $registration)->firstOrFail();

        abort_unless($registration->type->isPaid(), 404);

        if ($registration->status !== RegistrationStatus::Pending || $registration->family->subscribed(RegistrationCheckout::SUBSCRIPTION_TYPE)) {
            return redirect(Localization::pageUrl('register_success'));
        }

        // A 409 for Inertia visits (the browser leaves for Stripe), a redirect otherwise.
        return Inertia::location($checkout->start($registration));
    }

    /**
     * Options shared by the three templates.
     *
     * @return array<string, mixed>
     */
    private function commonProps(): array
    {
        return [
            'birthYears' => AgeGroup::fromConfig()->birthYears(),
            'relationships' => array_map(fn (GuardianRelationship $relationship): string => $relationship->value, GuardianRelationship::cases()),
        ];
    }

    /**
     * What the thank-you page shows: no personal data beyond first names.
     *
     * @return array{type: string, trainingDate: string|null, players: list<array{name: string, category: string}>}
     */
    private function summary(Registration $registration): array
    {
        return [
            'type' => $registration->type->value,
            'trainingDate' => $registration->preferred_training_date?->locale(app()->getLocale())->translatedFormat(__('registration.mail_date_format')),
            'players' => $registration->players->map(fn ($player): array => [
                'name' => $player->first_name,
                'category' => $player->category,
            ])->values()->all(),
        ];
    }

    /**
     * A mail failure never loses the registration: it is stored already, the
     * error is logged.
     */
    private function sendClubEmail(Registration $registration): void
    {
        $clubAddress = config('club.registrations_email') ?: config('club.email') ?: config('mail.from.address');

        try {
            Mail::to($clubAddress)->send(new RegistrationSubmitted($registration));
        } catch (Throwable $exception) {
            Log::error('Registration email to the club could not be sent', ['reference' => $registration->reference, 'exception' => $exception->getMessage()]);
        }
    }

    private function sendGuardianEmail(Registration $registration): void
    {
        try {
            Mail::to($registration->guardian_email)->send(new RegistrationConfirmation($registration));
        } catch (Throwable $exception) {
            Log::error('Registration confirmation could not be sent', ['reference' => $registration->reference, 'exception' => $exception->getMessage()]);
        }
    }
}
