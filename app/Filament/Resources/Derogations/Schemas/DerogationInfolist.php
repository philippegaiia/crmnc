<?php

namespace App\Filament\Resources\Derogations\Schemas;

use App\Enums\DerogationStatus;
use App\Models\Derogation;
use App\Services\IngredientReviewSubmissionService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DerogationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dérogation')
                    ->description("L'ingrédient reste non approuvé ; seul l'usage indiqué est autorisé.")
                    ->schema([
                        TextEntry::make('labIngredient.commercial_name')->label('Ingrédient'),
                        TextEntry::make('labIngredient.company.legal_name')->label('Société'),
                        TextEntry::make('derived_status')
                            ->label('Statut')
                            ->badge()
                            ->state(fn (Derogation $record): DerogationStatus => $record->status())
                            ->hint(fn (Derogation $record): ?string => self::ingredientChanged($record)
                                ? "Sans effet : l'ingrédient a changé depuis"
                                : null)
                            ->hintColor('danger'),
                        TextEntry::make('scope')->label('Portée')->badge(),
                        TextEntry::make('target')->label('Concerne')->state(fn (Derogation $record): string => $record->targetLabel()),
                        TextEntry::make('effective_from')->label('À partir du')->date('d/m/Y'),
                        TextEntry::make('expires_at')->label("Jusqu'au")->date('d/m/Y')->placeholder('Permanente'),
                        TextEntry::make('grantedBy.name')->label('Accordée par'),
                        TextEntry::make('granted_at')->label('Accordée le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('reason')->label('Motif')->columnSpanFull(),
                        TextEntry::make('conditions')->label('Conditions')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Levée')
                    ->visible(fn (Derogation $record): bool => $record->lifted_at !== null)
                    ->schema([
                        TextEntry::make('lifted_at')->label('Levée le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('liftedBy.name')->label('Par'),
                        TextEntry::make('lift_reason')->label('Motif')->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    private static function ingredientChanged(Derogation $derogation): bool
    {
        $ingredient = $derogation->labIngredient;

        return $ingredient !== null
            && $derogation->status() === DerogationStatus::Active
            && app(IngredientReviewSubmissionService::class)->fingerprintFor($ingredient, []) !== $derogation->ingredient_fingerprint;
    }
}
