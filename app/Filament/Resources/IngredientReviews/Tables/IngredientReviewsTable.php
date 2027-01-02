<?php

namespace App\Filament\Resources\IngredientReviews\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class IngredientReviewsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->columns([
                TextColumn::make('submission_snapshot.commercial_name')
                    ->label('Ingrédient'),
                TextColumn::make('labIngredient.company.legal_name')
                    ->label('Société')
                    ->searchable(),
                TextColumn::make('submission_snapshot.ingredient_ref.display_name')
                    ->label('Ingrédient générique'),
                TextColumn::make('submission_snapshot.supplier.legal_name')
                    ->label('Fournisseur'),
                TextColumn::make('submitted_at')
                    ->label('Soumise le')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('reviewer.name')
                    ->label('Évaluateur')
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label('Statut')
                    ->badge(),
                TextColumn::make('decision')
                    ->label('Décision')
                    ->badge()
                    ->placeholder('-'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
