<?php

namespace Database\Factories;

use App\Enums\SubscriptionPaymentStatus;
use App\Models\Registration;
use App\Models\SubscriptionPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionPayment>
 */
class SubscriptionPaymentFactory extends Factory
{
    /**
     * A paid monthly invoice for one player.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $registration = Registration::factory();

        return [
            'registration_id' => $registration,
            'family_id' => fn (array $attributes): int => Registration::find($attributes['registration_id'])->family_id,
            'stripe_invoice_id' => 'in_'.fake()->unique()->bothify('????????????????'),
            'stripe_subscription_id' => 'sub_'.fake()->bothify('????????????????'),
            'status' => SubscriptionPaymentStatus::Paid,
            'amount' => 10_000,
            'currency' => 'usd',
            'period_start' => now()->startOfMonth(),
            'period_end' => now()->startOfMonth()->addMonth(),
            'paid_at' => now(),
            'attempt_count' => 1,
        ];
    }

    public function failed(string $reason = 'Your card was declined.'): static
    {
        return $this->state(fn (): array => [
            'status' => SubscriptionPaymentStatus::Failed,
            'paid_at' => null,
            'failure_reason' => $reason,
            'failed_at' => now(),
        ]);
    }
}
