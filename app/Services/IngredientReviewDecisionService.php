<?php

namespace App\Services;

use App\Enums\DocumentControlStatus;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Models\Document;
use App\Models\IngredientReview;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Human decisions on laboratory ingredient reviews (BUILD_SPEC §4.4, §5).
 *
 * Every transition is applied as a conditional update on the review's current status, so two evaluators acting
 * at once cannot both succeed: SQLite ignores row locks, and the status check is what serializes decisions.
 */
class IngredientReviewDecisionService
{
    private const int MAX_COMMENT_LENGTH = 5000;

    public function __construct(
        private readonly IngredientReviewSubmissionService $submissionService,
        private readonly FollowUpNotifier $notifier,
    ) {}

    public function startReview(IngredientReview $review, User $reviewer): IngredientReview
    {
        Gate::forUser($reviewer)->authorize('decide', $review);

        return $this->transition($review, $reviewer, [IngredientReviewStatus::Submitted], [
            'status' => IngredientReviewStatus::UnderReview,
            'reviewer_id' => $reviewer->getKey(),
        ]);
    }

    public function requestInformation(IngredientReview $review, User $reviewer, string $comment): IngredientReview
    {
        Gate::forUser($reviewer)->authorize('decide', $review);

        return $this->transition($review, $reviewer, $this->openStatuses(), [
            'status' => IngredientReviewStatus::InformationRequested,
            'reviewer_id' => $reviewer->getKey(),
            'comment' => $this->requiredComment($comment),
        ]);
    }

    public function approve(IngredientReview $review, User $reviewer, ?CarbonInterface $validUntil, ?string $comment = null): IngredientReview
    {
        Gate::forUser($reviewer)->authorize('decide', $review);

        if ($validUntil !== null && $validUntil->copy()->startOfDay()->lessThan(ParisCalendar::today())) {
            throw ValidationException::withMessages([
                'valid_until' => "La date de validité ne peut pas être antérieure à aujourd'hui.",
            ]);
        }

        return $this->transition(
            $review,
            $reviewer,
            $this->openStatuses(),
            [
                'status' => IngredientReviewStatus::Decided,
                'decision' => IngredientReviewDecision::Approved,
                'decided_at' => now(),
                'reviewer_id' => $reviewer->getKey(),
                'valid_until' => $validUntil?->toDateString(),
                'comment' => $this->optionalComment($comment),
            ],
            documentStatus: DocumentControlStatus::Validated,
            requireUnchangedIngredient: true,
        );
    }

    public function refuse(IngredientReview $review, User $reviewer, string $comment): IngredientReview
    {
        Gate::forUser($reviewer)->authorize('decide', $review);

        return $this->transition(
            $review,
            $reviewer,
            $this->openStatuses(),
            [
                'status' => IngredientReviewStatus::Decided,
                'decision' => IngredientReviewDecision::Refused,
                'decided_at' => now(),
                'reviewer_id' => $reviewer->getKey(),
                'comment' => $this->requiredComment($comment),
            ],
            documentStatus: DocumentControlStatus::Refused,
        );
    }

    /**
     * @param  list<IngredientReviewStatus>  $allowedStatuses
     * @param  array<string, mixed>  $changes
     */
    private function transition(
        IngredientReview $review,
        User $reviewer,
        array $allowedStatuses,
        array $changes,
        ?DocumentControlStatus $documentStatus = null,
        bool $requireUnchangedIngredient = false,
    ): IngredientReview {
        return DB::transaction(function () use ($review, $reviewer, $allowedStatuses, $changes, $documentStatus, $requireUnchangedIngredient): IngredientReview {
            $freshReview = IngredientReview::query()
                ->with('labIngredient.documents')
                ->whereKey($review->getKey())
                ->firstOrFail();

            $this->ensureLatestReview($freshReview);
            $this->ensureAllowedStatus($freshReview, $allowedStatuses);

            if ($requireUnchangedIngredient) {
                $this->ensureIngredientUnchanged($freshReview);
            }

            $updatedRows = IngredientReview::query()
                ->whereKey($freshReview->getKey())
                ->whereIn('status', array_map(fn (IngredientReviewStatus $status): string => $status->value, $allowedStatuses))
                ->update([...$this->serialize($changes), 'updated_at' => now()]);

            if ($updatedRows === 0) {
                throw ValidationException::withMessages([
                    'review' => 'Cette revue a déjà été traitée par un autre évaluateur.',
                ]);
            }

            if ($documentStatus !== null) {
                Document::query()
                    ->whereIn('id', $freshReview->submitted_document_ids ?? [])
                    ->update([
                        'control_status' => $documentStatus->value,
                        'verified_by' => $reviewer->getKey(),
                        'verified_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $freshReview->refresh();
            $this->notifier->ingredientReviewed($freshReview, $reviewer);

            return $freshReview;
        });
    }

    private function ensureLatestReview(IngredientReview $review): void
    {
        $latestReviewId = IngredientReview::query()
            ->where('lab_ingredient_id', $review->lab_ingredient_id)
            ->max('id');

        if ((int) $latestReviewId !== $review->getKey()) {
            throw ValidationException::withMessages([
                'review' => 'Seule la dernière soumission peut être décidée.',
            ]);
        }
    }

    /**
     * @param  list<IngredientReviewStatus>  $allowedStatuses
     */
    private function ensureAllowedStatus(IngredientReview $review, array $allowedStatuses): void
    {
        if (! in_array($review->status, $allowedStatuses, true)) {
            throw ValidationException::withMessages([
                'review' => 'Cette action n\'est pas possible pour une revue au statut « '.$review->status->getLabel().' ».',
            ]);
        }
    }

    private function ensureIngredientUnchanged(IngredientReview $review): void
    {
        $ingredient = $review->labIngredient;
        $currentFingerprint = $this->submissionService->fingerprintFor(
            $ingredient,
            $this->submissionService->documentIdsFor($ingredient),
        );

        if ($currentFingerprint !== $review->submitted_fingerprint) {
            throw ValidationException::withMessages([
                'review' => "L'ingrédient a changé depuis la soumission ; une nouvelle soumission est nécessaire.",
            ]);
        }
    }

    private function requiredComment(string $comment): string
    {
        $trimmedComment = trim($comment);

        if ($trimmedComment === '') {
            throw ValidationException::withMessages([
                'comment' => 'Un commentaire est obligatoire.',
            ]);
        }

        return $this->limitedComment($trimmedComment);
    }

    private function optionalComment(?string $comment): ?string
    {
        $trimmedComment = trim((string) $comment);

        return $trimmedComment === '' ? null : $this->limitedComment($trimmedComment);
    }

    private function limitedComment(string $comment): string
    {
        if (mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw ValidationException::withMessages([
                'comment' => 'Le commentaire ne peut pas dépasser '.self::MAX_COMMENT_LENGTH.' caractères.',
            ]);
        }

        return $comment;
    }

    /**
     * @return list<IngredientReviewStatus>
     */
    private function openStatuses(): array
    {
        return [IngredientReviewStatus::Submitted, IngredientReviewStatus::UnderReview];
    }

    /**
     * Convert enum values for the query-builder update, which bypasses model casts.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function serialize(array $changes): array
    {
        return array_map(
            fn (mixed $value): mixed => $value instanceof \BackedEnum ? $value->value : $value,
            $changes,
        );
    }
}
