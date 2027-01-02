<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\Companies\CompanyResource;
use App\Services\FollowUpService;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListCompanies extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = CompanyResource::class;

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
            'prospects' => $this->followUpTab('Prospects', $followUp->prospects(...), 'warning'),
            'members' => $this->followUpTab('Adhérents actifs', $followUp->activeMembers(...), 'success'),
            'former' => $this->followUpTab('Anciens adhérents', $followUp->formerMembers(...), 'gray'),
            'spain' => $this->followUpTab('Espagne', $followUp->spanish(...), 'gray'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
