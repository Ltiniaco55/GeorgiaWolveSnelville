<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Billing rule: the cut-off day
    |--------------------------------------------------------------------------
    |
    | Join from the 1st up to this day (included) and you pay the current month
    | now. Join after it and the rest of the month is free: the first monthly
    | charge is on the 1st of the next month. Single source of truth for the
    | rule: the home calculator, the plan notes and (phase 7) Cashier read it.
    |
    */

    'cutoff_day' => 15,

    /*
    |--------------------------------------------------------------------------
    | Timezone
    |--------------------------------------------------------------------------
    |
    | The club's timezone: "today" and the cut-off day are counted here, not in
    | UTC or in the visitor's timezone.
    |
    */

    'timezone' => 'America/New_York',

    /*
    |--------------------------------------------------------------------------
    | Prices
    |--------------------------------------------------------------------------
    |
    | In cents of USD. Sample prices from the old website; the annual plan is
    | pending confirmation by the client. The uniform is a one-time payment.
    |
    */

    'currency' => 'usd',

    'prices' => [
        'free_trial' => 0,
        'monthly' => 10_000,
        'annual' => 100_000,
        'uniform' => 8_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Stripe prices
    |--------------------------------------------------------------------------
    |
    | The Stripe Price IDs that Cashier charges, per player (quantity). Monthly
    | bills every month; annual bills every 12 months, starting the month that
    | the cut-off rule picks; the uniform is a one-time charge. The amounts in
    | Stripe must match "prices" above (products gw_monthly, gw_annual and
    | gw_uniform). The free trial has no Stripe price.
    |
    */

    'stripe_prices' => [
        'monthly' => env('STRIPE_PRICE_MONTHLY'),
        'annual' => env('STRIPE_PRICE_ANNUAL'),
        'uniform' => env('STRIPE_PRICE_UNIFORM'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Stripe products
    |--------------------------------------------------------------------------
    |
    | The plans' products, for the first period paid in Checkout (a one-time
    | line item of "prices" above): Stripe does not allow one-time charges of
    | a recurring price. Same IDs in test and live mode.
    |
    */

    'stripe_products' => [
        'monthly' => env('STRIPE_PRODUCT_MONTHLY', 'gw_monthly'),
        'annual' => env('STRIPE_PRODUCT_ANNUAL', 'gw_annual'),
    ],

];
