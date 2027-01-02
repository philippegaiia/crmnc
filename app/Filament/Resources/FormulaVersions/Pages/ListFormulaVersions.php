<?php

namespace App\Filament\Resources\FormulaVersions\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Services\FollowUpService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListFormulaVersions extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = FormulaVersionResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if (! $this->isStaff()) {
            return [];
        }

        $followUp = app(FollowUpService::class);

        return [
            'all' => Tab::make('Toutes'),
            'to_complete' => $this->followUpTab('Ingrédients à associer', $followUp->versionsToComplete(...), 'warning'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
