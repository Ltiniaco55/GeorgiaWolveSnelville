<?php

namespace App\Support;

use App\Enums\RegistrationType;
use Carbon\CarbonImmutable;

/**
 * The day-15 billing rule (config/billing.php): what a family pays the day it
 * joins, and when the next charge is. Amounts are per player.
 *
 * - Joining from the 1st to the cut-off day: the plan starts this month and its
 *   first period (one month, or 12 months on the annual plan) is paid now. It
 *   renews on the 1st after that period.
 * - Joining after the cut-off day: nothing today; the rest of the month is free,
 *   the plan starts next month and its first charge is on the 1st of it.
 *
 * Dates are counted in the club's timezone.
 */
class BillingStartCalculator
{
    public function __construct(
        public readonly int $cutoffDay,
        public readonly int $monthlyPrice,
        public readonly string $timezone,
        public readonly int $annualPrice = 0,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            cutoffDay: (int) config('billing.cutoff_day'),
            monthlyPrice: (int) config('billing.prices.monthly'),
            timezone: (string) config('billing.timezone'),
            annualPrice: (int) config('billing.prices.annual'),
        );
    }

    /**
     * Today in the club's timezone, at midnight.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfDay();
    }

    /**
     * @return array{pays_current_month: bool, due_today: int, first_charge_on: CarbonImmutable}
     */
    public function forJoinDate(CarbonImmutable $joinDate): array
    {
        $paysCurrentMonth = $joinDate->day <= $this->cutoffDay;

        return [
            'pays_current_month' => $paysCurrentMonth,
            'due_today' => $paysCurrentMonth ? $this->monthlyPrice : 0,
            'first_charge_on' => $joinDate->startOfMonth()->addMonthNoOverflow()->startOfDay(),
        ];
    }

    /**
     * The rule for a paid plan: whether the first period is paid today, what is
     * due today per player, the month the plan starts and the next charge (the
     * subscription's billing cycle anchor, always a 1st).
     *
     * @return array{pays_now: bool, due_today: int, starts_on: CarbonImmutable, next_charge_on: CarbonImmutable}
     */
    public function forPlan(RegistrationType $plan, CarbonImmutable $joinDate): array
    {
        $paysNow = $joinDate->day <= $this->cutoffDay;
        $thisMonth = $joinDate->startOfMonth()->startOfDay();
        $startsOn = $paysNow ? $thisMonth : $thisMonth->addMonthNoOverflow();
        $periodMonths = $plan === RegistrationType::Annual ? 12 : 1;

        return [
            'pays_now' => $paysNow,
            'due_today' => $paysNow ? ($plan === RegistrationType::Annual ? $this->annualPrice : $this->monthlyPrice) : 0,
            'starts_on' => $startsOn,
            'next_charge_on' => $paysNow ? $startsOn->addMonthsNoOverflow($periodMonths) : $startsOn,
        ];
    }
}
