<?php

namespace App\Models;

use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Services\IngredientReviewSubmissionService;
use App\Services\ParisCalendar;
use Database\Factories\DerogationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

/**
 * Authorization of one precise use of an ingredient that is not approved; it never changes the ingredient's review.
 *
 * @property DerogationScope $scope
 * @property bool $is_permanent
 * @property string|null $max_percentage
 * @property Carbon $effective_from
 * @property Carbon|null $expires_at
 * @property Carbon|null $lifted_at
 */
#[Fillable([
    'lab_ingredient_id',
    'scope',
    'formula_version_id',
    'formula_line_id',
    'product_id',
    'max_percentage',
    'reason',
    'conditions',
    'ingredient_fingerprint',
    'granted_by',
    'granted_at',
    'effective_from',
    'is_permanent',
    'expires_at',
    'lifted_at',
    'lifted_by',
    'lift_reason',
])]
class Derogation extends Model
{
    /** @use HasFactory<DerogationFactory> */
    use HasFactory;

    protected $attributes = ['is_permanent' => false];

    /** @return BelongsTo<LabIngredient, $this> */
    public function labIngredient(): BelongsTo
    {
        return $this->belongsTo(LabIngredient::class);
    }

    /** @return BelongsTo<FormulaVersion, $this> */
    public function formulaVersion(): BelongsTo
    {
        return $this->belongsTo(FormulaVersion::class);
    }

    /** @return BelongsTo<FormulaLine, $this> */
    public function formulaLine(): BelongsTo
    {
        return $this->belongsTo(FormulaLine::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<User, $this> */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function liftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }

    public function status(): DerogationStatus
    {
        return match (true) {
            $this->lifted_at !== null => DerogationStatus::Lifted,
            $this->effective_from->greaterThan(ParisCalendar::today()) => DerogationStatus::Upcoming,
            ! $this->is_permanent && $this->expires_at?->lessThan(ParisCalendar::today()) === true => DerogationStatus::Expired,
            default => DerogationStatus::Active,
        };
    }

    /**
     * Readable name of what the derogation applies to.
     */
    public function targetLabel(): string
    {
        $version = $this->formulaVersion ?? $this->formulaLine?->version;
        $versionLabel = $version === null ? '' : $version->formula->internal_code.' · v'.$version->version_number;

        $limit = $this->max_percentage === null
            ? ''
            : ' (jusqu\'à '.Number::format((float) $this->max_percentage, maxPrecision: 4, locale: 'fr').' %)';

        return match ($this->scope) {
            DerogationScope::AllUses => 'Tous les usages',
            DerogationScope::Version => $versionLabel.$limit,
            DerogationScope::Line => $versionLabel.' · ligne '.($this->formulaLine->position ?? '-').$limit,
            DerogationScope::Product => (string) $this->product?->name,
        };
    }

    /**
     * Whether this derogation allows the same use for longer, without a day in between and for the same composition.
     */
    public function prolongs(self $ending): bool
    {
        if ($ending->is_permanent || $ending->expires_at === null) {
            return false;
        }

        $sameUse = $this->scope === DerogationScope::AllUses || ($this->scope === $ending->scope
            && $this->formula_version_id === $ending->formula_version_id
            && $this->formula_line_id === $ending->formula_line_id
            && $this->product_id === $ending->product_id);

        return $sameUse
            && $this->lab_ingredient_id === $ending->lab_ingredient_id
            && $this->ingredient_fingerprint === $ending->ingredient_fingerprint
            && ($this->max_percentage === null || (float) $this->max_percentage >= (float) $ending->max_percentage)
            && $this->effective_from->lessThanOrEqualTo($ending->expires_at->copy()->addDay())
            && ($this->is_permanent || $this->expires_at?->greaterThan($ending->expires_at) === true);
    }

    /**
     * Whether the ingredient still is the one the derogation was granted for.
     */
    public function matchesIngredient(LabIngredient $ingredient): bool
    {
        return app(IngredientReviewSubmissionService::class)->fingerprintFor($ingredient, []) === $this->ingredient_fingerprint;
    }

    /**
     * Warning shown next to the status when an active derogation no longer covers anything.
     */
    public function ineffectiveReason(): ?string
    {
        return $this->status() === DerogationStatus::Active && $this->labIngredient !== null && ! $this->matchesIngredient($this->labIngredient)
            ? "Sans effet : l'ingrédient a changé depuis"
            : null;
    }

    public static function existsFor(string $column, mixed $id): bool
    {
        return self::query()->where($column, $id)->exists();
    }

    /**
     * Keep the records a derogation points to, so a decision never loses its subject.
     */
    public static function guardTargetDeletion(string $column, mixed $id, string $errorKey = 'derogation'): void
    {
        if (self::existsFor($column, $id)) {
            throw ValidationException::withMessages([
                $errorKey => 'Suppression impossible : une dérogation porte sur cet élément.',
            ]);
        }
    }

    protected function casts(): array
    {
        return [
            'scope' => DerogationScope::class,
            'granted_at' => 'datetime',
            'effective_from' => 'date',
            'is_permanent' => 'boolean',
            'expires_at' => 'date',
            'lifted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw ValidationException::withMessages([
                'derogation' => 'Une dérogation accordée ne peut pas être modifiée ; levez-la puis accordez-en une autre.',
            ]);
        });

        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'derogation' => 'Une dérogation ne peut pas être supprimée.',
            ]);
        });
    }
}
