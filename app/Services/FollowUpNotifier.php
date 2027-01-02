<?php

namespace App\Services;

use App\Enums\AttestationStatus;
use App\Enums\FormulaVersionStatus;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Filament\Resources\IngredientReviews\IngredientReviewResource;
use App\Filament\Resources\LabIngredients\LabIngredientResource;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Models\Activity;
use App\Models\Attestation;
use App\Models\Derogation;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\FollowUpNotification;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Tells people what was submitted to them or decided about their files.
 *
 * Messages leave once the change is saved, never reach the person who acted, and never block a decision.
 * Comments and reasons are not copied: the link leads to them, behind sign-in.
 */
class FollowUpNotifier
{
    public function ingredientSubmitted(IngredientReview $review, User $actor): void
    {
        $this->send($actor, function () use ($review): array {
            $ingredient = $review->labIngredient;
            $isFirst = $ingredient->reviews()->where('id', '<', $review->getKey())->doesntExist();

            return [$this->committee(), new FollowUpNotification(
                $isFirst ? 'Nouvel ingrédient à revoir' : 'Ingrédient soumis de nouveau',
                "{$ingredient->commercial_name} ({$ingredient->company?->legal_name})",
                IngredientReviewResource::getUrl('view', ['record' => $review], panel: 'admin'),
            )];
        });
    }

    public function ingredientReviewed(IngredientReview $review, User $actor): void
    {
        $title = match (true) {
            $review->status === IngredientReviewStatus::InformationRequested => 'Informations demandées',
            $review->decision === IngredientReviewDecision::Approved => 'Ingrédient approuvé',
            $review->decision === IngredientReviewDecision::Refused => 'Ingrédient refusé',
            default => null,
        };

        if ($title === null) {
            return;
        }

        $this->send($actor, fn (): array => [$this->members($review->labIngredient->company_id), new FollowUpNotification(
            $title,
            $review->labIngredient->commercial_name,
            LabIngredientResource::getUrl('view', ['record' => $review->lab_ingredient_id], panel: 'portal'),
        )]);
    }

    public function formulaSubmitted(FormulaVersion $version, FormulaEvaluation $evaluation, User $actor): void
    {
        $this->send($actor, fn (): array => [$this->committee(), new FollowUpNotification(
            'Nouvelle formule à contrôler',
            "{$this->versionName($version)} ({$version->formula->company?->legal_name})",
            FormulaEvaluationResource::getUrl('view', ['record' => $evaluation], panel: 'admin'),
        )]);
    }

    public function formulaMoved(FormulaVersion $version, FormulaVersionStatus $status, User $actor): void
    {
        $title = match ($status) {
            FormulaVersionStatus::Incomplet => 'Dossier incomplet',
            FormulaVersionStatus::AttenteInfo => 'Informations demandées',
            FormulaVersionStatus::Accepte => 'Formule acceptée',
            FormulaVersionStatus::Refuse => 'Formule refusée',
            default => null,
        };

        if ($title === null) {
            return;
        }

        $this->send($actor, fn (): array => [$this->members($version->formula->company_id), new FollowUpNotification(
            $title,
            $this->versionName($version),
            FormulaVersionResource::getUrl('view', ['record' => $version], panel: 'portal'),
        )]);
    }

    /**
     * Members have no derogations screen, so the link opens the ingredient.
     */
    public function derogationChanged(Derogation $derogation, User $actor): void
    {
        $title = $derogation->lifted_at === null ? 'Dérogation accordée' : 'Dérogation levée';

        $this->send($actor, fn (): array => [$this->members($derogation->labIngredient->company_id), new FollowUpNotification(
            $title,
            $derogation->labIngredient->commercial_name,
            LabIngredientResource::getUrl('view', ['record' => $derogation->lab_ingredient_id], panel: 'portal'),
        )]);
    }

    public function membershipActivated(Membership $membership, User $actor): void
    {
        $this->send($actor, fn (): array => [$this->members($membership->company_id), new FollowUpNotification(
            'Adhésion activée',
            "Votre adhésion est valable {$membership->periodLabel()}.",
            MembershipResource::getUrl('view', ['record' => $membership], panel: 'portal'),
        )]);
    }

    public function attestationChanged(Attestation $attestation, User $actor): void
    {
        $this->send($actor, function () use ($attestation): array {
            [$title, $body] = match (true) {
                $attestation->status === AttestationStatus::Revoked => ['Attestation révoquée', "L'attestation {$attestation->number} n'est plus valable."],
                $attestation->replaced !== null => ['Attestation remplacée', "L'attestation {$attestation->number} remplace la {$attestation->replaced->number}."],
                default => ['Attestation disponible', "L'attestation {$attestation->number} peut être téléchargée."],
            };

            return [$this->members($attestation->company_id), new FollowUpNotification(
                $title,
                $body,
                AttestationResource::getUrl('view', ['record' => $attestation], panel: 'portal'),
            )];
        });
    }

    public function taskAssigned(Activity $task, User $actor): void
    {
        $this->send($actor, fn (): array => [User::query()->where('is_active', true)->whereKey($task->owner_id), new FollowUpNotification(
            'Nouvelle tâche',
            "{$task->type->getLabel()}, {$task->company()->withTrashed()->value('legal_name')}, pour le {$task->planned_on?->format('d/m/Y')}",
            CompanyResource::getUrl('view', ['record' => $task->company_id], panel: 'admin'),
        )]);
    }

    /**
     * Active evaluators, or the administrators when there are none.
     *
     * @return Builder<User>
     */
    private function committee(): Builder
    {
        $withRole = fn (UserRole $role): Builder => User::query()->where('is_active', true)->where('role', $role);

        return $withRole(UserRole::Evaluateur)->exists() ? $withRole(UserRole::Evaluateur) : $withRole(UserRole::Admin);
    }

    /**
     * @return Builder<User>
     */
    private function members(int $companyId): Builder
    {
        return User::query()->where('is_active', true)->where('role', UserRole::Adherent)->where('company_id', $companyId);
    }

    private function versionName(FormulaVersion $version): string
    {
        return "{$version->formula->internal_code}, version {$version->version_number}";
    }

    /**
     * @param  Closure(): array{Builder<User>, FollowUpNotification}  $message
     */
    private function send(User $actor, Closure $message): void
    {
        DB::afterCommit(function () use ($actor, $message): void {
            try {
                [$recipients, $notification] = $message();

                foreach ($recipients->whereKeyNot($actor->getKey())->get() as $recipient) {
                    $this->deliver($recipient, $notification);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * One person's failure does not keep the others from being told.
     */
    private function deliver(User $recipient, FollowUpNotification $notification): void
    {
        try {
            Notification::send($recipient, $notification);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
