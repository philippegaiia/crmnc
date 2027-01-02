<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Filament\Resources\Derogations\DerogationResource;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Filament\Resources\IngredientReviews\IngredientReviewResource;
use App\Models\Derogation;
use App\Models\FormulaEvaluation;
use App\Models\IngredientReview;

class EvaluatorAttention extends AttentionWidget
{
    protected static ?int $sort = 2;

    protected ?string $heading = 'Étude des dossiers';

    protected static function roles(): array
    {
        return [UserRole::Admin, UserRole::Evaluateur];
    }

    protected function getStats(): array
    {
        $followUp = $this->followUp();
        $evaluations = fn (string $tab): string => FormulaEvaluationResource::getUrl('index', ['tab' => $tab]);
        $underReview = $followUp->reviewsUnderReview(IngredientReview::query())->count();
        $late = $followUp->lateEvaluations(FormulaEvaluation::query())->count();

        return [
            $this->counter('Ingrédients à revoir', $followUp->reviewsToStart(IngredientReview::query()), IngredientReviewResource::getUrl('index', ['tab' => 'submitted']))
                ->description("{$underReview} en revue"),
            $this->counter('Dossiers à contrôler', $followUp->evaluationsToCheck(FormulaEvaluation::query()), $evaluations('to_check')),
            $this->counter('Dossiers en étude', $followUp->evaluationsUnderStudy(FormulaEvaluation::query()), $evaluations('under_study'))
                ->description("{$late} en retard")
                ->color($late > 0 ? 'danger' : 'gray'),
            $this->counter('Dérogations proches de leur fin', $followUp->expiringDerogations(Derogation::query()), DerogationResource::getUrl('index', ['tab' => 'expiring'])),
        ];
    }
}
