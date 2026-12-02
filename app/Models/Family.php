<?php

namespace App\Models;

use Database\Factories\FamilyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Laravel\Cashier\Billable;

/**
 * A family: the Stripe customer (Cashier's billable model). One card and one
 * subscription whose quantity is the number of active players. Found by the
 * guardian's email; every form the family sends is a registration of it.
 * Stripe uses `name` and `email` for the customer and the receipts.
 *
 * @property string $email
 * @property string $name
 */
class Family extends Model
{
    use Billable;

    /** @use HasFactory<FamilyFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = ['email', 'name'];

    /**
     * The family for this email, created with this name if it is new. The public
     * form is not authenticated, so an existing family is never renamed from it.
     */
    public static function forGuardian(string $email, string $name): self
    {
        return self::firstOrCreate(['email' => self::normalizeEmail($email)], ['name' => $name]);
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * @return HasManyThrough<RegistrationPlayer, Registration, $this>
     */
    public function players(): HasManyThrough
    {
        return $this->hasManyThrough(RegistrationPlayer::class, Registration::class);
    }

    /**
     * Players on a paid plan who have not left: the quantity of the subscription.
     */
    public function billablePlayerCount(): int
    {
        return $this->players()
            ->active()
            ->whereHas('registration', fn (Builder $registration) => $registration->paid())
            ->count();
    }
}
