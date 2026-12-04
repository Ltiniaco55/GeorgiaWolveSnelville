<?php

use App\Enums\RegistrationType;
use App\Support\BillingStartCalculator;
use Carbon\CarbonImmutable;

/**
 * The day-15 rule: what joining a plan on a given day costs today and when the
 * next charge is.
 */
function calculator(): BillingStartCalculator
{
    return new BillingStartCalculator(cutoffDay: 15, monthlyPrice: 10_000, timezone: 'America/New_York', annualPrice: 100_000);
}

test('joining up to the cut-off day pays the month now', function (string $date) {
    $start = calculator()->forJoinDate(CarbonImmutable::parse($date, 'America/New_York'));

    expect($start['pays_current_month'])->toBeTrue()
        ->and($start['due_today'])->toBe(10_000)
        ->and($start['first_charge_on']->toDateString())->toBe('2026-12-01');
})->with(['the 1st' => '2026-11-01', 'the 15th' => '2026-11-15']);

test('joining after the cut-off day pays nothing today and is first charged on the 1st', function (string $date) {
    $start = calculator()->forJoinDate(CarbonImmutable::parse($date, 'America/New_York'));

    expect($start['pays_current_month'])->toBeFalse()
        ->and($start['due_today'])->toBe(0)
        ->and($start['first_charge_on']->toDateString())->toBe('2026-12-01');
})->with(['the 16th' => '2026-11-16', 'the 30th' => '2026-11-30']);

test('the first charge rolls over to January in December', function () {
    expect(calculator()->forJoinDate(CarbonImmutable::parse('2026-12-31', 'America/New_York'))['first_charge_on']->toDateString())
        ->toBe('2027-01-01');
});

test('the first charge after January 31 is February 1, not March', function () {
    expect(calculator()->forJoinDate(CarbonImmutable::parse('2027-01-31', 'America/New_York'))['first_charge_on']->toDateString())
        ->toBe('2027-02-01');
});

/**
 * @return array{pays_now: bool, due_today: int, starts_on: string, next_charge_on: string}
 */
function planStart(RegistrationType $plan, string $joinDate): array
{
    $start = calculator()->forPlan($plan, CarbonImmutable::parse($joinDate, 'America/New_York'));

    return [...$start, 'starts_on' => $start['starts_on']->toDateString(), 'next_charge_on' => $start['next_charge_on']->toDateString()];
}

test('monthly plan: by the cut-off day the month is paid now and it renews on the 1st', function (string $date) {
    expect(planStart(RegistrationType::Monthly, $date))->toBe([
        'pays_now' => true, 'due_today' => 10_000, 'starts_on' => '2026-11-01', 'next_charge_on' => '2026-12-01',
    ]);
})->with(['the 1st' => '2026-11-01', 'the 15th' => '2026-11-15']);

test('monthly plan: after the cut-off day nothing is paid now and the first charge is the 1st', function (string $date) {
    expect(planStart(RegistrationType::Monthly, $date))->toBe([
        'pays_now' => false, 'due_today' => 0, 'starts_on' => '2026-12-01', 'next_charge_on' => '2026-12-01',
    ]);
})->with(['the 16th' => '2026-11-16', 'the last day' => '2026-11-30']);

test('annual plan: by the cut-off day 12 months from this month are paid now', function () {
    expect(planStart(RegistrationType::Annual, '2026-11-15'))->toBe([
        'pays_now' => true, 'due_today' => 100_000, 'starts_on' => '2026-11-01', 'next_charge_on' => '2027-11-01',
    ]);
});

test('annual plan: after the cut-off day the year starts next month and is charged on its 1st', function () {
    expect(planStart(RegistrationType::Annual, '2026-12-16'))->toBe([
        'pays_now' => false, 'due_today' => 0, 'starts_on' => '2027-01-01', 'next_charge_on' => '2027-01-01',
    ]);
});

test('February and leap years only move the dates to the next 1st', function () {
    expect(planStart(RegistrationType::Monthly, '2028-02-29')['next_charge_on'])->toBe('2028-03-01')
        ->and(planStart(RegistrationType::Annual, '2028-02-15')['next_charge_on'])->toBe('2029-02-01')
        ->and(planStart(RegistrationType::Monthly, '2027-01-31')['next_charge_on'])->toBe('2027-02-01');
});

test('the next charge is at midnight in the club timezone, also across a daylight saving change', function () {
    // Daylight saving time starts on March 14, 2027 in Georgia.
    $nextCharge = calculator()->forPlan(RegistrationType::Monthly, CarbonImmutable::parse('2027-03-10', 'America/New_York'))['next_charge_on'];

    expect($nextCharge->format('Y-m-d H:i T'))->toBe('2027-04-01 00:00 EDT');
});
