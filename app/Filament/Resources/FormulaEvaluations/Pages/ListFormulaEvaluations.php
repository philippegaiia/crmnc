<?php

namespace App\Filament\Resources\FormulaEvaluations\Pages;

use App\Enums\EvaluationStatus;
use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Services\FollowUpService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListFormulaEvaluations extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = FormulaEvaluationResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $followUp = app(FollowUpService::class);

        return [
            'to_check' => $this->followUpTab('À contrôler', $followUp->evaluationsToCheck(...), 'warning'),
            'incomplete' => $this->followUpTab('Incomplètes', $followUp->incompleteEvaluations(...), 'danger'),
            'under_study' => $this->followUpTab('En étude', $followUp->evaluationsUnderStudy(...), 'info'),
            'waiting' => $this->followUpTab('En attente', $followUp->waitingEvaluations(...), EvaluationStatus::Waiting->getColor()),
            'decided' => $this->followUpTab('Décidées', fn (Builder $query): Builder => $query->where('workflow_status', EvaluationStatus::Decided), EvaluationStatus::Decided->getColor()),
        ];
    }
}
