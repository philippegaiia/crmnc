<?php

namespace App\Filament\Resources\FormulaVersions\Schemas;

use App\Models\FormulaVersion;
use App\Services\FormulaReadinessService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Number;

/**
 * Read-only view of a formula version; submitted versions are only shown here (BUILD_SPEC §6 rule 5).
 */
class FormulaVersionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Version')
                    ->schema([
                        TextEntry::make('formula.internal_code')->label('Formule'),
                        TextEntry::make('version_number')->label('Version')->prefix('v'),
                        TextEntry::make('workflow_status')->label('Statut')->badge(),
                        TextEntry::make('submitted_at')->label('Soumise le')->dateTime('d/m/Y H:i')->placeholder('Non soumise'),
                        TextEntry::make('version_note')->label('Note')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Évaluation')
                    ->visible(fn (FormulaVersion $record): bool => $record->evaluation !== null)
                    ->schema([
                        TextEntry::make('evaluation.workflow_status')->label('Avancement')->badge(),
                        TextEntry::make('evaluation.due_at')
                            ->label('Échéance prévue')
                            ->dateTime('d/m/Y')
                            ->placeholder('Démarre quand le dossier est complet')
                            ->hint(fn (FormulaVersion $record): ?string => $record->evaluation?->paused_at === null ? null : 'Délai suspendu'),
                        TextEntry::make('evaluation.decision')->label('Décision')->badge()->placeholder('-'),
                        TextEntry::make('evaluation.status_comment')
                            ->label('Demande du comité')
                            ->visible(fn (FormulaVersion $record): bool => filled($record->evaluation?->status_comment))
                            ->columnSpanFull(),
                        TextEntry::make('evaluation.summary')
                            ->label('Synthèse du comité')
                            ->visible(fn (FormulaVersion $record): bool => filled($record->evaluation?->summary))
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Composition')
                    ->description(fn (FormulaVersion $record): ?string => $record->isSubmitted()
                        ? 'Composition figée à la soumission. Une correction passe par une nouvelle version.'
                        : null)
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->label('Composition')
                            ->hiddenLabel()
                            ->table([
                                RepeatableEntry\TableColumn::make('Ingrédient générique'),
                                RepeatableEntry\TableColumn::make('Ingrédient du laboratoire'),
                                RepeatableEntry\TableColumn::make('%')->width('6rem'),
                            ])
                            ->schema([
                                TextEntry::make('ingredient.display_name'),
                                TextEntry::make('labIngredient.commercial_name')->placeholder('À sélectionner'),
                                TextEntry::make('percentage')
                                    ->formatStateUsing(fn (mixed $state): string => self::percent((float) $state))
                                    ->placeholder('-'),
                            ]),
                        TextEntry::make('formula_total')
                            ->label('Total de la formule')
                            ->state(fn (FormulaVersion $record): string => self::percent(app(FormulaReadinessService::class)->assess($record)['total']))
                            ->badge(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function percent(float $value): string
    {
        return Number::format($value, precision: 0, maxPrecision: 4, locale: 'fr').' %';
    }
}
