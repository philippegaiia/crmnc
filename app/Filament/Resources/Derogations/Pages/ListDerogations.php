<?php

namespace App\Filament\Resources\Derogations\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\Derogations\DerogationResource;
use App\Services\FollowUpService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListDerogations extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = DerogationResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $followUp = app(FollowUpService::class);

        return [
            'all' => Tab::make('Toutes'),
            'expiring' => $this->followUpTab('Échéance proche', $followUp->expiringDerogations(...), 'warning'),
        ];
    }
}
