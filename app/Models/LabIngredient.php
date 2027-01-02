<?php

namespace App\Models;

use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\OrganicCertificationStatus;
use Carbon\CarbonInterface;
use Database\Factories\LabIngredientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int $company_id
 * @property int $ingredient_ref_id
 * @property int $supplier_id
 * @property string $commercial_name
 * @property string|null $supplier_reference
 * @property string|null $grade
 * @property OrganicCertificationStatus $organic_certification_status
 * @property string|null $organic_content_percentage
 * @property IngredientRef $ingredientRef
 * @property Supplier $supplier
 */
#[Fillable(['company_id', 'ingredient_ref_id', 'supplier_id', 'commercial_name', 'supplier_reference', 'grade', 'organic_certification_status', 'organic_content_percentage', 'notes'])]
class LabIngredient extends Model
{
    /** @use HasFactory<LabIngredientFactory> */
    use HasFactory;

    protected $attributes = [
        'organic_certification_status' => OrganicCertificationStatus::Unknown->value,
    ];

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<IngredientRef, $this> */
    public function ingredientRef(): BelongsTo
    {
        return $this->belongsTo(IngredientRef::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<FormulaLine, $this> */
    public function formulaLines(): HasMany
    {
        return $this->hasMany(FormulaLine::class);
    }

    /** @return MorphMany<Document, $this> */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * Documents with an end date that no longer one replaces.
     *
     * @return MorphMany<Document, $this>
     */
    public function expiringDocuments(): MorphMany
    {
        return $this->documents()->whereNotNull('valid_until')->notReplaced();
    }

    /**
     * First end date of the approval in force or of a document.
     */
    public function nextDeadline(): ?CarbonInterface
    {
        $review = $this->latestReview;

        return collect([
            $review?->decision === IngredientReviewDecision::Approved ? $review->valid_until : null,
            ...$this->expiringDocuments->pluck('valid_until'),
        ])->filter()->min();
    }

    /** @return HasMany<Derogation, $this> */
    public function derogations(): HasMany
    {
        return $this->hasMany(Derogation::class);
    }

    /** @return HasMany<IngredientReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(IngredientReview::class);
    }

    /** @return HasOne<IngredientReview, $this> */
    public function latestReview(): HasOne
    {
        return $this->hasOne(IngredientReview::class)->latestOfMany();
    }

    /**
     * IDs of documents captured by any review snapshot, read from the loaded reviews relation.
     *
     * The relation is loaded once and reused, so per-item form checks do not query per document.
     *
     * @return list<int>
     */
    public function reviewedDocumentIds(): array
    {
        $this->loadMissing('reviews');

        return self::documentIdsFromReviews($this->reviews);
    }

    /**
     * IDs of documents captured by any review snapshot, always read fresh from the database.
     *
     * @return list<int>
     */
    public static function reviewedDocumentIdsFor(int $ingredientId): array
    {
        return self::documentIdsFromReviews(
            IngredientReview::query()->where('lab_ingredient_id', $ingredientId)->get(['submitted_document_ids']),
        );
    }

    /**
     * @param  iterable<IngredientReview>  $reviews
     * @return list<int>
     */
    private static function documentIdsFromReviews(iterable $reviews): array
    {
        $documentIds = [];

        foreach ($reviews as $review) {
            foreach ($review->submitted_document_ids ?? [] as $documentId) {
                $documentIds[] = (int) $documentId;
            }
        }

        return array_values(array_unique($documentIds));
    }

    public function hasPendingReview(): bool
    {
        return $this->reviews()
            ->whereIn('status', [
                IngredientReviewStatus::Submitted,
                IngredientReviewStatus::UnderReview,
            ])
            ->exists();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'organic_certification_status' => OrganicCertificationStatus::class,
            'organic_content_percentage' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (LabIngredient $ingredient): void {
            Derogation::guardTargetDeletion('lab_ingredient_id', $ingredient->getKey());
        });

        static::updating(function (LabIngredient $ingredient): void {
            if ($ingredient->isDirty('company_id')
                && ($ingredient->reviews()->exists() || $ingredient->derogations()->exists() || $ingredient->formulaLines()->exists())) {
                throw ValidationException::withMessages([
                    'data.company_id' => 'Cet ingrédient est déjà utilisé ou examiné : il ne peut pas changer de société.',
                ]);
            }
        });

        static::saving(function (LabIngredient $ingredient): void {
            if ($ingredient->exists
                && $ingredient->isDirty([
                    'ingredient_ref_id',
                    'supplier_id',
                    'commercial_name',
                    'supplier_reference',
                    'grade',
                    'organic_certification_status',
                    'organic_content_percentage',
                ])
                && $ingredient->hasPendingReview()) {
                throw ValidationException::withMessages([
                    'review' => 'Les informations soumises ne peuvent pas être modifiées pendant la revue.',
                ]);
            }

            if ($ingredient->organic_content_percentage === null) {
                return;
            }

            $percentage = (float) $ingredient->organic_content_percentage;

            if ($percentage < 0 || $percentage > 100) {
                throw ValidationException::withMessages([
                    'organic_content_percentage' => 'Le pourcentage bio doit être compris entre 0 et 100.',
                ]);
            }
        });
    }
}
