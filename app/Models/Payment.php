<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Money really received or refunded. The amount is always positive; the type gives the direction.
 *
 * @property Carbon $paid_on
 * @property string $amount
 * @property PaymentType $type
 * @property PaymentMethod $method
 * @property Carbon|null $cancelled_at
 */
#[Fillable([
    'membership_id',
    'paid_on',
    'amount',
    'type',
    'method',
    'reference',
    'recorded_by',
    'cancelled_at',
    'cancelled_by',
    'cancel_reason',
])]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Amount in cents, negative for a refund and zero once cancelled.
     */
    public function signedCents(): int
    {
        if ($this->cancelled_at !== null) {
            return 0;
        }

        $cents = (int) round((float) $this->amount * 100);

        return $this->type === PaymentType::Refund ? -$cents : $cents;
    }

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'amount' => 'decimal:2',
            'type' => PaymentType::class,
            'method' => PaymentMethod::class,
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw ValidationException::withMessages([
                'payment' => 'Un paiement ne peut pas être modifié ; annulez-le puis saisissez-en un autre.',
            ]);
        });

        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'payment' => 'Un paiement ne peut pas être supprimé ; annulez-le.',
            ]);
        });
    }
}
