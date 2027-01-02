<?php

namespace App\Filament\Resources\LabIngredients\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\LabIngredients\LabIngredientResource;
use App\Services\FollowUpService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListLabIngredients extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = LabIngredientResource::class;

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
            'all' => Tab::make('Tous'),
            'expiring' => $this->followUpTab('Échéance proche', $followUp->expiringIngredients(...), 'warning'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
