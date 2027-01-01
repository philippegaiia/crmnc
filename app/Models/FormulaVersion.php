<?php

namespace App\Models;

use App\Enums\FormulaVersionStatus;
use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\FormulaVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

/**
 * @property FormulaVersionStatus $workflow_status
 * @property CarbonInterface|null $submitted_at
 */
#[Fillable(['formula_id', 'version_number', 'workflow_status', 'submitted_at', 'version_note', 'created_by'])]
class FormulaVersion extends Model
{
    /** @use HasFactory<FormulaVersionFactory> */
    use HasFactory;

    protected $attributes = ['workflow_status' => FormulaVersionStatus::Brouillon->value];

    /** @return BelongsTo<Formula, $this> */
    public function formula(): BelongsTo
    {
        return $this->belongsTo(Formula::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<FormulaLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FormulaLine::class)->orderBy('position');
    }

    /** @return HasOne<FormulaEvaluation, $this> */
    public function evaluation(): HasOne
    {
        return $this->hasOne(FormulaEvaluation::class);
    }

    /** @return HasMany<Product, $this> */
    public function currentProducts(): HasMany
    {
        return $this->hasMany(Product::class, 'current_formula_version_id');
    }

    /**
     * @param  Builder<FormulaVersion>  $query
     * @return Builder<FormulaVersion>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->role === UserRole::Adherent
            ? $query->whereHas('formula', fn (Builder $formulaQuery): Builder => $formulaQuery->where('company_id', $user->company_id))
            : $query;
    }

    protected function casts(): array
    {
        return [
            'workflow_status' => FormulaVersionStatus::class,
            'submitted_at' => 'datetime',
        ];
    }

    public function displayName(): string
    {
        return $this->formula->internal_code.' · v'.$this->version_number;
    }

    /**
     * Whether this version has been submitted and is therefore frozen (BUILD_SPEC §6 rule 5).
     */
    public function isSubmitted(): bool
    {
        return $this->submitted_at !== null;
    }

    /**
     * Whether the version with this ID is submitted, read fresh from the database.
     */
    public static function isSubmittedId(mixed $versionId): bool
    {
        return $versionId !== null && self::query()->whereKey($versionId)->whereNotNull('submitted_at')->exists();
    }

    protected static function booted(): void
    {
        static::updating(function (FormulaVersion $version): void {
            if (array_diff(array_keys($version->getDirty()), ['workflow_status', 'updated_at']) !== []
                && ($version->getRawOriginal('submitted_at') !== null || self::isSubmittedId($version->getKey()))) {
                throw self::frozenException();
            }

            if ($version->isDirty('workflow_status')
                && $version->getRawOriginal('submitted_at') !== null
                && ! FormulaVersionStatus::from($version->getRawOriginal('workflow_status'))->canTransitionTo($version->workflow_status)) {
                throw ValidationException::withMessages([
                    'formula' => "Ce changement de statut n'est pas possible pour une version soumise.",
                ]);
            }
        });

        static::deleting(function (FormulaVersion $version): void {
            if ($version->getRawOriginal('submitted_at') !== null || self::isSubmittedId($version->getKey())) {
                throw self::frozenException();
            }

            Derogation::guardTargetDeletion('formula_version_id', $version->getKey());

            foreach ($version->lines()->pluck('id') as $lineId) {
                Derogation::guardTargetDeletion('formula_line_id', $lineId);
            }
        });
    }

    public static function frozenException(): ValidationException
    {
        return ValidationException::withMessages([
            'formula' => 'Une version soumise ne peut plus être modifiée ; créez une nouvelle version.',
        ]);
    }
}
