<?php

namespace App\Models;

use App\Enums\SubscriptionPaymentStatus;
use Database\Factories\SubscriptionPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Stripe invoice of a family subscription, recorded from the webhooks
 * invoice.paid and invoice.payment_failed (SubscriptionInvoices). Amounts in
 * cents. One row per invoice: retries update it.
 *
 * @property string $stripe_invoice_id
 * @property SubscriptionPaymentStatus $status
 * @property int $amount
 * @property int $attempt_count
 * @property int|null $failure_notified_attempt
 * @property Carbon|null $paid_at
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 */
class SubscriptionPayment extends Model
{
    /** @use HasFactory<SubscriptionPaymentFactory> */
    use HasFactory;

    /**
     * Only written by SubscriptionInvoices, from what Stripe returns.
     *
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriptionPaymentStatus::class,
            'amount' => 'integer',
            'attempt_count' => 'integer',
            'failure_notified_attempt' => 'integer',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Family, $this>
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }
}
