<?php

namespace App\Filament\Resources\FormulaEvaluations\Pages;

use App\Enums\EvaluationStatus;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Models\FormulaEvaluation;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListFormulaEvaluations extends ListRecords
{
    protected static string $resource = FormulaEvaluationResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'to_check' => $this->statusTab('À contrôler', [EvaluationStatus::ToCheck, EvaluationStatus::Incomplete]),
            'under_study' => $this->statusTab('En étude', [EvaluationStatus::UnderStudy]),
            'waiting' => $this->statusTab('En attente', [EvaluationStatus::Waiting]),
            'decided' => $this->statusTab('Décidées', [EvaluationStatus::Decided]),
        ];
    }

    /**
     * @param  list<EvaluationStatus>  $statuses
     */
    private function statusTab(string $label, array $statuses): Tab
    {
        return Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('workflow_status', $statuses))
            ->badge(fn (): int => FormulaEvaluation::query()->whereIn('workflow_status', $statuses)->count())
            ->badgeColor($statuses[0]->getColor());
    }
}
