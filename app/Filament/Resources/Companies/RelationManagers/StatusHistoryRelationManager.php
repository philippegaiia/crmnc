<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Resources\Companies\Pages\ViewCompany;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * Hidden from members by CommercialStatusHistoryPolicy::viewAny().
 */
class StatusHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'statusHistory';

    protected static ?string $title = 'Statuts';

    /**
     * Receiving the event is enough to show the new row.
     */
    #[On(ViewCompany::STATUS_CHANGED)]
    public function showStatusChange(): void {}

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('changement de statut')
            ->pluralModelLabel('changements de statut')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('changedBy'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i'),
                TextColumn::make('from_status')->label('De')->badge()->placeholder('-'),
                TextColumn::make('to_status')->label('À')->badge(),
                TextColumn::make('reason')->label('Motif')->wrap()->placeholder('-'),
                TextColumn::make('changedBy.name')->label('Par')->placeholder('-'),
            ]);
    }
}
