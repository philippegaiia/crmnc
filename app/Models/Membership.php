<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Services\ParisCalendar;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * One membership period of a company. Payments never change its status; activation is a manual decision.
 *
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $amount_due
 * @property MembershipStatus $status
 * @property Carbon|null $activated_at
 * @property Carbon|null $terminated_on
 */
#[Fillable([
    'company_id',
    'starts_on',
    'ends_on',
    'amount_due',
    'currency',
    'status',
    'activated_at',
    'activated_by',
    'terminated_on',
    'terminated_by',
    'termination_reason',
])]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => MembershipStatus::Pending->value,
        'currency' => 'EUR',
    ];

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<Attestation, $this> */
    public function attestations(): HasMany
    {
        return $this->hasMany(Attestation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /** @return BelongsTo<User, $this> */
    public function terminatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'terminated_by');
    }

    /**
     * Stored status, refined with the dates: an active membership can be upcoming or expired.
     */
    public function currentStatus(): MembershipStatus
    {
        return match (true) {
            $this->status !== MembershipStatus::Active => $this->status,
            $this->starts_on->greaterThan(ParisCalendar::today()) => MembershipStatus::Upcoming,
            $this->ends_on->lessThan(ParisCalendar::today()) => MembershipStatus::Expired,
            default => MembershipStatus::Active,
        };
    }

    public function periodLabel(): string
    {
        return 'du '.$this->starts_on->format('d/m/Y').' au '.$this->ends_on->format('d/m/Y');
    }

    /**
     * Memberships that are active today, in Paris.
     *
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function scopeCoveringToday(Builder $query): Builder
    {
        $today = ParisCalendar::today();

        return $query
            ->where('status', MembershipStatus::Active)
            ->whereDate('starts_on', '<=', $today)
            ->whereDate('ends_on', '>=', $today);
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'amount_due' => 'decimal:2',
            'status' => MembershipStatus::class,
            'activated_at' => 'datetime',
            'terminated_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Membership $membership): void {
            $editable = match ($membership->getRawOriginal('status')) {
                MembershipStatus::Pending->value => ['starts_on', 'ends_on', 'amount_due'],
                MembershipStatus::Active->value => ['amount_due'],
                default => [],
            };

            if (array_diff(array_keys($membership->getDirty()), $editable) !== []) {
                throw ValidationException::withMessages([
                    'membership' => 'Cette adhésion ne peut plus être modifiée ainsi ; utilisez les actions prévues.',
                ]);
            }
        });

        static::deleting(function (Membership $membership): void {
            if ($membership->getRawOriginal('status') !== MembershipStatus::Pending->value || $membership->payments()->exists()) {
                throw ValidationException::withMessages([
                    'membership' => 'Seule une adhésion en attente et sans paiement peut être supprimée.',
                ]);
            }
        });
    }
}
