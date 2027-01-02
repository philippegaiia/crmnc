<?php

namespace App\Models;

use App\Enums\ActivityType;
use App\Enums\CompanyCommercialStatus;
use App\Enums\CompanyOrigin;
use App\Enums\Language;
use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * @property CompanyCommercialStatus $commercial_status
 */
#[Fillable([
    'legal_name',
    'usual_name',
    'commercial_status',
    'origin',
    'preferred_language',
    'address_line_1',
    'address_line_2',
    'postal_code',
    'city',
    'region',
    'country_code',
    'phone',
    'email',
    'website',
    'linkedin_url',
    'instagram_url',
    'notes_internal',
    'is_listed_publicly',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'commercial_status' => CompanyCommercialStatus::DemandeInfo->value,
        'is_listed_publicly' => true,
    ];

    /** @return BelongsTo<Country, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code');
    }

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return BelongsToMany<ProductCategory, $this> */
    public function productCategories(): BelongsToMany
    {
        return $this->belongsToMany(ProductCategory::class)->withTimestamps();
    }

    /** @return HasMany<Formula, $this> */
    public function formulas(): HasMany
    {
        return $this->hasMany(Formula::class);
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<LabIngredient, $this> */
    public function labIngredients(): HasMany
    {
        return $this->hasMany(LabIngredient::class);
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Postal address, one element per line, without the missing parts.
     *
     * @return list<string>
     */
    public function addressLines(): array
    {
        return array_values(array_filter([
            $this->address_line_1,
            $this->address_line_2,
            trim($this->postal_code.' '.$this->city),
            $this->country?->name_fr,
        ], filled(...)));
    }

    /** @return HasMany<Attestation, $this> */
    public function attestations(): HasMany
    {
        return $this->hasMany(Attestation::class);
    }

    /** @return HasMany<Activity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function lastDoneOn(ActivityType $type): ?CarbonInterface
    {
        return $this->activities()->where('type', $type)->whereNotNull('done_on')->latest('done_on')->first()?->done_on;
    }

    /** @return HasMany<CommercialStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(CommercialStatusHistory::class);
    }

    public function isActiveMember(): bool
    {
        return $this->memberships()->coveringToday()->exists();
    }

    /**
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->role === UserRole::Adherent) {
            return $query->whereKey($user->company_id);
        }

        return $query;
    }

    protected function casts(): array
    {
        return [
            'commercial_status' => CompanyCommercialStatus::class,
            'origin' => CompanyOrigin::class,
            'preferred_language' => Language::class,
            'is_listed_publicly' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Company $company): void {
            $company->statusHistory()->create([
                'to_status' => $company->commercial_status,
                'changed_by' => Auth::id(),
            ]);
        });

        static::updating(function (Company $company): void {
            if ($company->isDirty('commercial_status')) {
                throw ValidationException::withMessages([
                    'commercial_status' => 'Le statut commercial se change avec « Changer le statut », pour garder son historique.',
                ]);
            }
        });
    }
}
