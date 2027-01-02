<?php

namespace App\Services;

use App\Enums\AttestationStatus;
use App\Enums\CompanyCommercialStatus;
use App\Enums\EvaluationStatus;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\Language;
use App\Enums\MembershipStatus;
use App\Enums\PaymentType;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Defines every « à traiter » list once, so that a list and its counter can never disagree.
 */
class FollowUpService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly AttestationIssuanceService $attestations,
    ) {}

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function openTasks(Builder $query): Builder
    {
        return $query->open()->has('company');
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function tasksOf(Builder $query, User $user): Builder
    {
        return $this->openTasks($query)->where('owner_id', $user->getKey());
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function lateTasks(Builder $query): Builder
    {
        return $this->openTasks($query)->late();
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function doneActivities(Builder $query): Builder
    {
        return $query->whereNotNull('done_on')->has('company');
    }

    /**
     * Statuses of companies that are not members yet and still worth following.
     *
     * @return list<CompanyCommercialStatus>
     */
    public static function prospectStatuses(): array
    {
        return [
            CompanyCommercialStatus::DemandeInfo,
            CompanyCommercialStatus::Prospect,
            CompanyCommercialStatus::DossierEnvoye,
            CompanyCommercialStatus::Relance,
        ];
    }

    /**
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function prospects(Builder $query): Builder
    {
        return $query->whereIn('commercial_status', self::prospectStatuses());
    }

    /**
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function activeMembers(Builder $query): Builder
    {
        return $query->whereIn('id', Membership::query()->coveringToday()->select('company_id'));
    }

    /**
     * Companies that were members and have neither a current nor an upcoming active membership.
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function formerMembers(Builder $query): Builder
    {
        $today = ParisCalendar::today();

        return $query
            ->whereIn('id', Membership::query()->whereNotNull('activated_at')->whereDate('starts_on', '<=', $today)->select('company_id'))
            ->whereNotIn('id', Membership::query()->where('status', MembershipStatus::Active)->whereDate('ends_on', '>=', $today)->select('company_id'));
    }

    /**
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    public function spanish(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where('country_code', 'ES')
            ->orWhere('preferred_language', Language::Spanish));
    }

    /**
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function pendingMemberships(Builder $query): Builder
    {
        return $this->ofExistingCompanies($query)->where('status', MembershipStatus::Pending);
    }

    /**
     * Active memberships that end soon, or ended recently, without a later one. A later one given up before it began does not count.
     *
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function renewals(Builder $query): Builder
    {
        return $this->endingAround($this->ofExistingCompanies($query), 'ends_on')
            ->where('status', MembershipStatus::Active)
            ->whereNotExists(fn (QueryBuilder $later): QueryBuilder => $later
                ->from('memberships', 'later')
                ->whereColumn('later.company_id', 'memberships.company_id')
                ->whereColumn('later.starts_on', '>', 'memberships.starts_on')
                ->where(fn (QueryBuilder $kept): QueryBuilder => $kept
                    ->where('later.status', '!=', MembershipStatus::Terminated)
                    ->orWhereColumn('later.terminated_on', '>=', 'later.starts_on')));
    }

    /**
     * Pending or active memberships that received less than what is due, compared in cents.
     *
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function unpaidMemberships(Builder $query): Builder
    {
        return $this->ofExistingCompanies($query)
            ->whereIn('status', [MembershipStatus::Pending, MembershipStatus::Active])
            ->whereRaw(
                'ROUND(memberships.amount_due * 100) > COALESCE((SELECT SUM(ROUND(CASE WHEN payments.type = ? THEN -payments.amount ELSE payments.amount END * 100)) FROM payments WHERE payments.membership_id = memberships.id AND payments.cancelled_at IS NULL), 0)',
                [PaymentType::Refund->value],
            );
    }

    /**
     * Memberships active today without an attestation in force, when at least one product can be attested.
     *
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function attestationsToPrepare(Builder $query): Builder
    {
        $ids = $this->ofExistingCompanies(Membership::query())
            ->coveringToday()
            ->whereDoesntHave('attestations', fn (Builder $query): Builder => $query->where('status', AttestationStatus::Issued))
            ->with('company')
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->company !== null && $this->attestations->eligibleProducts($membership->company)->isNotEmpty())
            ->modelKeys();

        return $query->whereKey($ids);
    }

    /**
     * @param  Builder<FormulaEvaluation>  $query
     * @return Builder<FormulaEvaluation>
     */
    public function evaluationsToCheck(Builder $query): Builder
    {
        return $query->where('workflow_status', EvaluationStatus::ToCheck);
    }

    /**
     * @param  Builder<FormulaEvaluation>  $query
     * @return Builder<FormulaEvaluation>
     */
    public function incompleteEvaluations(Builder $query): Builder
    {
        return $query->where('workflow_status', EvaluationStatus::Incomplete);
    }

    /**
     * @param  Builder<FormulaEvaluation>  $query
     * @return Builder<FormulaEvaluation>
     */
    public function evaluationsUnderStudy(Builder $query): Builder
    {
        return $query->where('workflow_status', EvaluationStatus::UnderStudy);
    }

    /**
     * @param  Builder<FormulaEvaluation>  $query
     * @return Builder<FormulaEvaluation>
     */
    public function lateEvaluations(Builder $query): Builder
    {
        return $this->evaluationsUnderStudy($query)->where('due_at', '<', now());
    }

    /**
     * Latest submissions waiting for an evaluator.
     *
     * @param  Builder<IngredientReview>  $query
     * @return Builder<IngredientReview>
     */
    public function reviewsToStart(Builder $query): Builder
    {
        return $this->latestReviews($query)->where('status', IngredientReviewStatus::Submitted);
    }

    /**
     * @param  Builder<IngredientReview>  $query
     * @return Builder<IngredientReview>
     */
    public function reviewsUnderReview(Builder $query): Builder
    {
        return $this->latestReviews($query)->where('status', IngredientReviewStatus::UnderReview);
    }

    /**
     * Draft versions of formulas in use with a line that has no laboratory ingredient.
     *
     * @param  Builder<FormulaVersion>  $query
     * @return Builder<FormulaVersion>
     */
    public function versionsToComplete(Builder $query): Builder
    {
        return $query
            ->whereNull('submitted_at')
            ->whereHas('formula', fn (Builder $query): Builder => $query->where('is_active', true))
            ->whereHas('lines', fn (Builder $query): Builder => $query->whereNull('lab_ingredient_id'));
    }

    /**
     * Ingredients whose approval or one of their documents ends soon, or ended recently.
     *
     * @param  Builder<LabIngredient>  $query
     * @return Builder<LabIngredient>
     */
    public function expiringIngredients(Builder $query): Builder
    {
        $approvals = $this->endingAround($this->latestReviews(IngredientReview::query()), 'valid_until')
            ->where('status', IngredientReviewStatus::Decided)
            ->where('decision', IngredientReviewDecision::Approved);
        $documents = $this->endingAround(Document::query()->notReplaced(), 'valid_until')
            ->where('documentable_type', (new LabIngredient)->getMorphClass());

        return $query->where(fn (Builder $query): Builder => $query
            ->whereIn('id', $approvals->select('lab_ingredient_id'))
            ->orWhereIn('id', $documents->select('documentable_id')));
    }

    /**
     * Derogations that end soon, or ended recently, and that no later one prolongs for the same use.
     *
     * @param  Builder<Derogation>  $query
     * @return Builder<Derogation>
     */
    public function expiringDerogations(Builder $query): Builder
    {
        return $this->endingAround($query, 'expires_at')
            ->where('is_permanent', false)
            ->whereNull('lifted_at')
            ->whereNotExists(function (QueryBuilder $longer): void {
                $longer->from('derogations', 'longer')
                    ->whereColumn('longer.lab_ingredient_id', 'derogations.lab_ingredient_id')
                    ->whereColumn('longer.scope', 'derogations.scope')
                    ->whereNull('longer.lifted_at')
                    ->where(fn (QueryBuilder $end): QueryBuilder => $end
                        ->where('longer.is_permanent', true)
                        ->orWhereColumn('longer.expires_at', '>', 'derogations.expires_at'));

                foreach (['formula_version_id', 'formula_line_id', 'product_id'] as $target) {
                    $longer->where(fn (QueryBuilder $same): QueryBuilder => $same
                        ->whereColumn("longer.{$target}", "derogations.{$target}")
                        ->orWhere(fn (QueryBuilder $none): QueryBuilder => $none->whereNull("longer.{$target}")->whereNull("derogations.{$target}")));
                }
            });
    }

    /**
     * Keep what ends within the alert period, before or after today.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function endingAround(Builder $query, string $column): Builder
    {
        $days = $this->settings->alertDays();

        return $query
            ->whereDate($column, '>=', ParisCalendar::today()->subDays($days))
            ->whereDate($column, '<=', ParisCalendar::today()->addDays($days));
    }

    /**
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    private function ofExistingCompanies(Builder $query): Builder
    {
        return $query->whereIn('company_id', Company::query()->select('id'));
    }

    /**
     * Keep only the last submission of each ingredient: earlier ones have been answered.
     *
     * @param  Builder<IngredientReview>  $query
     * @return Builder<IngredientReview>
     */
    public function latestReviews(Builder $query): Builder
    {
        return $query->whereIn('ingredient_reviews.id', IngredientReview::query()->selectRaw('max(id)')->groupBy('lab_ingredient_id'));
    }
}
