<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cashier's webhook controller (/stripe/webhook, bound in AppServiceProvider).
 * Cashier only checks the Stripe signature when STRIPE_WEBHOOK_SECRET is set;
 * outside local and the tests, a missing secret rejects every webhook instead
 * of trusting unsigned requests.
 */
class StripeWebhookController extends WebhookController
{
    public function __construct()
    {
        parent::__construct();

        if (! config('cashier.webhook.secret') && ! app()->environment(['local', 'testing'])) {
            $this->middleware(function (Request $request, Closure $next): Response {
                Log::critical('Stripe webhook rejected: STRIPE_WEBHOOK_SECRET is not set');

                abort(Response::HTTP_SERVICE_UNAVAILABLE, 'Stripe webhook secret is not configured.');
            });
        }
    }
}
