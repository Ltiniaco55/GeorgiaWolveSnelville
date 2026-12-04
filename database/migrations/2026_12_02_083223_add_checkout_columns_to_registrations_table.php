<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paid plans: the last Stripe Checkout Session started for the registration,
     * the date of the first subscription charge (day-15 rule, fixed when the
     * Checkout starts) and when the payment was completed.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->string('stripe_checkout_session_id')->nullable()->index()->after('status');
            $table->date('next_charge_on')->nullable()->after('stripe_checkout_session_id');
            $table->timestamp('activated_at')->nullable()->after('next_charge_on');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['stripe_checkout_session_id', 'next_charge_on', 'activated_at']);
        });
    }
};
