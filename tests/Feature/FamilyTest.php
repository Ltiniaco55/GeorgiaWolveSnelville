<?php

use App\Models\Family;
use App\Models\Registration;
use App\Models\RegistrationPlayer;
use Laravel\Cashier\Cashier;

/**
 * The family is the Stripe customer: one per guardian email, and its
 * subscription quantity is the number of active players on a paid plan.
 */
test('the family is the billable model for Cashier', function () {
    expect(Cashier::$customerModel)->toBe(Family::class);
});

test('a guardian email always leads to the same family, whatever its case or spaces', function () {
    $family = Family::forGuardian('  Ana@Example.com ', 'Ana García');

    expect($family->email)->toBe('ana@example.com')
        ->and(Family::forGuardian('ana@example.COM', 'Someone Else')->is($family))->toBeTrue()
        ->and(Family::count())->toBe(1);
});

test('the public form never renames an existing family', function () {
    Family::forGuardian('ana@example.com', 'Ana García');

    expect(Family::forGuardian('ana@example.com', 'Someone Else')->name)->toBe('Ana García');
});

test('the billable players are the active ones on a paid plan', function () {
    $family = Family::factory()->create();

    $monthly = Registration::factory()->for($family)->create();
    RegistrationPlayer::factory()->for($monthly)->count(2)->create();
    RegistrationPlayer::factory()->for($monthly)->withdrawn()->create();

    $laterSibling = Registration::factory()->for($family)->create();
    RegistrationPlayer::factory()->for($laterSibling)->create();

    $freeTrial = Registration::factory()->for($family)->freeTrial()->create();
    RegistrationPlayer::factory()->for($freeTrial)->create();

    RegistrationPlayer::factory()->create(); // another family

    expect($family->billablePlayerCount())->toBe(3);
});
