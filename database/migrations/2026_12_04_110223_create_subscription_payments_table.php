<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per Stripe invoice of a family subscription (webhooks invoice.paid
     * and invoice.payment_failed): what was charged, for which period, and the
     * last failed attempt. The invoice id is unique, so a charge is never counted
     * twice; failure_notified_attempt keeps one email per failed attempt.
     */
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained()->cascadeOnDelete();
            $table->string('stripe_invoice_id')->collation('utf8mb4_bin')->unique();
            $table->string('stripe_subscription_id')->collation('utf8mb4_bin')->index();
            $table->string('status', 20);
            $table->unsignedInteger('amount');
            $table->string('currency', 3);
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('failure_reason', 500)->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedSmallInteger('failure_notified_attempt')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
