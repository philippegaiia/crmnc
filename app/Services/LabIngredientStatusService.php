<?php

namespace App\Services;

use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\LabIngredientStatus;
use App\Models\IngredientReview;
use App\Models\LabIngredient;

class LabIngredientStatusService
{
    public function __construct(
        private readonly IngredientReviewSubmissionService $submissionService,
    ) {}

    public function status(LabIngredient $ingredient): LabIngredientStatus
    {
        $review = $ingredient->latestReview;

        if (! $review instanceof IngredientReview) {
            return LabIngredientStatus::NotSubmitted;
        }

        return match ($review->status) {
            IngredientReviewStatus::Submitted => LabIngredientStatus::Submitted,
            IngredientReviewStatus::UnderReview => LabIngredientStatus::UnderReview,
            IngredientReviewStatus::InformationRequested => LabIngredientStatus::InformationRequested,
            IngredientReviewStatus::Decided => $this->decidedStatus($ingredient, $review),
        };
    }

    public function hasValidApproval(LabIngredient $ingredient): bool
    {
        return $this->status($ingredient) === LabIngredientStatus::Approved;
    }

    /**
     * Whether the latest review is an approval that no longer matches the ingredient's current fingerprint.
     */
    public function hasChangedSinceApproval(LabIngredient $ingredient): bool
    {
        $review = $ingredient->latestReview;

        return $review instanceof IngredientReview
            && $review->status === IngredientReviewStatus::Decided
            && $review->decision === IngredientReviewDecision::Approved
            && ! $this->matchesSubmittedFingerprint($ingredient, $review);
    }

    private function decidedStatus(LabIngredient $ingredient, IngredientReview $review): LabIngredientStatus
    {
        if ($review->decision === IngredientReviewDecision::Refused) {
            return LabIngredientStatus::Refused;
        }

        if ($review->decision !== IngredientReviewDecision::Approved
            || ! $this->matchesSubmittedFingerprint($ingredient, $review)) {
            return LabIngredientStatus::NotSubmitted;
        }

        if ($review->valid_until !== null && $review->valid_until->lessThan(ParisCalendar::today())) {
            return LabIngredientStatus::Expired;
        }

        return LabIngredientStatus::Approved;
    }

    private function matchesSubmittedFingerprint(LabIngredient $ingredient, IngredientReview $review): bool
    {
        return $this->submissionService->fingerprintFor(
            $ingredient,
            $this->submissionService->documentIdsFor($ingredient),
        ) === $review->submitted_fingerprint;
    }
}
