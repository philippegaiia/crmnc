<?php

namespace App\Filament\Resources\Attestations\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Services\FollowUpService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListAttestations extends ListRecords
{
    use HasFollowUpTabs;

    protected static string $resource = AttestationResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if (! $this->isStaff()) {
            return [];
        }

        return [
            'all' => Tab::make('Toutes'),
            'to_complete' => $this->followUpTab('À compléter', app(FollowUpService::class)->attestationsToComplete(...), 'warning'),
        ];
    }
}
