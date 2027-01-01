<?php

namespace App\Filament\Resources\Derogations\Tables;

use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Models\Derogation;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DerogationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('granted_at', 'desc')
            ->columns([
                TextColumn::make('labIngredient.commercial_name')->label('Ingrédient')->searchable(),
                TextColumn::make('labIngredient.company.legal_name')->label('Société')->searchable(),
                TextColumn::make('scope')
                    ->label('Portée')
                    ->badge()
                    ->description(fn (Derogation $record): ?string => $record->scope === DerogationScope::AllUses ? null : $record->targetLabel()),
                TextColumn::make('derived_status')
                    ->label('Statut')
                    ->badge()
                    ->state(fn (Derogation $record): DerogationStatus => $record->status())
                    ->description(fn (Derogation $record): ?string => $record->ineffectiveReason()),
                TextColumn::make('effective_from')->label('À partir du')->date('d/m/Y')->sortable(),
                TextColumn::make('expires_at')->label("Jusqu'au")->date('d/m/Y')->placeholder('Permanente')->sortable(),
            ])
            ->filters([
                SelectFilter::make('scope')->label('Portée')->options(DerogationScope::class),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
