<?php

namespace App\Filament\Resources\LabIngredients\Schemas;

use App\Enums\DerogationStatus;
use App\Enums\LabIngredientStatus;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\LabIngredient;
use App\Services\LabIngredientStatusService;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;

class LabIngredientInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identification fournisseur')
                    ->schema([
                        TextEntry::make('company.legal_name')
                            ->label('Société'),
                        TextEntry::make('ingredientRef.display_name')
                            ->label('Ingrédient générique'),
                        TextEntry::make('supplier.legal_name')
                            ->label('Fournisseur'),
                        TextEntry::make('commercial_name')
                            ->label('Nom commercial'),
                        TextEntry::make('supplier_reference')
                            ->label('Référence fournisseur')
                            ->placeholder('-'),
                        TextEntry::make('grade')
                            ->label('Grade')
                            ->placeholder('-'),
                        TextEntry::make('notes')
                            ->label('Notes')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Caractéristiques biologiques')
                    ->schema([
                        TextEntry::make('validation_status')
                            ->label('Statut de validation')
                            ->badge()
                            ->state(fn (LabIngredient $record): LabIngredientStatus => app(LabIngredientStatusService::class)->status($record))
                            ->hint(fn (LabIngredient $record): ?string => app(LabIngredientStatusService::class)->hasChangedSinceApproval($record)
                                ? 'Modifié depuis l\'approbation : à soumettre de nouveau'
                                : null)
                            ->hintColor('danger'),
                        TextEntry::make('ingredientRef.origin')
                            ->label('Origine générique')
                            ->badge(),
                        TextEntry::make('ingredientRef.organic_eligibility')
                            ->label('Éligibilité bio générique')
                            ->badge(),
                        TextEntry::make('organic_certification_status')
                            ->label('Statut biologique de la matière')
                            ->badge(),
                        TextEntry::make('organic_content_percentage')
                            ->label('Part biologique certifiée')
                            ->suffix(' %')
                            ->placeholder('À déterminer'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Documents justificatifs')
                    ->schema([
                        RepeatableEntry::make('documents')
                            ->label('Documents')
                            ->schema([
                                TextEntry::make('type')
                                    ->label('Type')
                                    ->badge(),
                                TextEntry::make('file_path')
                                    ->label('Fichier')
                                    ->formatStateUsing(fn (Document $record): string => $record->original_name)
                                    ->url(fn (Document $record): string => Storage::disk('local')->temporaryUrl(
                                        $record->file_path,
                                        now()->addMinutes(5),
                                    ))
                                    ->openUrlInNewTab(),
                                TextEntry::make('received_date')
                                    ->label('Reçu / émis le')
                                    ->date(),
                                TextEntry::make('issuer')
                                    ->label('Émetteur')
                                    ->placeholder('-'),
                                TextEntry::make('valid_until')
                                    ->label("Valide jusqu'au")
                                    ->date()
                                    ->placeholder('-'),
                                TextEntry::make('control_status')
                                    ->label('Contrôle')
                                    ->badge(),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpanFull(),
                Section::make('Dérogations')
                    ->description("Usages autorisés alors que l'ingrédient n'est pas approuvé.")
                    ->visible(fn (LabIngredient $record): bool => $record->derogations()->exists())
                    ->schema([
                        RepeatableEntry::make('derogation_list')
                            ->label('Dérogations')
                            ->hiddenLabel()
                            ->state(fn (LabIngredient $record): array => $record->derogations()
                                ->with(['formulaVersion.formula', 'formulaLine.version.formula', 'product'])
                                ->latest('id')
                                ->get()
                                ->all())
                            ->schema([
                                TextEntry::make('derived_status')
                                    ->label('Statut')
                                    ->badge()
                                    ->state(fn (Derogation $record): DerogationStatus => $record->status())
                                    ->hint(fn (Derogation $record): ?string => $record->ineffectiveReason()),
                                TextEntry::make('target')
                                    ->label('Concerne')
                                    ->state(fn (Derogation $record): string => $record->targetLabel()),
                                TextEntry::make('effective_from')->label('À partir du')->date('d/m/Y'),
                                TextEntry::make('expires_at')
                                    ->label("Jusqu'au")
                                    ->date('d/m/Y')
                                    ->placeholder('Permanente'),
                                TextEntry::make('reason')->label('Motif')->columnSpanFull(),
                                TextEntry::make('conditions')->label('Conditions')->placeholder('-')->columnSpanFull(),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpanFull(),
                Section::make('Historique des revues')
                    ->description('Chaque soumission et la décision du comité scientifique, de la plus récente à la plus ancienne.')
                    ->schema([
                        RepeatableEntry::make('review_history')
                            ->label('Historique des revues')
                            ->hiddenLabel()
                            ->state(fn (LabIngredient $record): array => $record->reviews()->with('reviewer')->latest('id')->get()->all())
                            ->placeholder('Aucune soumission pour le moment.')
                            ->schema([
                                TextEntry::make('submitted_at')
                                    ->label('Soumise le')
                                    ->dateTime('d/m/Y H:i'),
                                TextEntry::make('status')
                                    ->label('Statut')
                                    ->badge(),
                                TextEntry::make('decision')
                                    ->label('Décision')
                                    ->badge()
                                    ->placeholder('-'),
                                TextEntry::make('decided_at')
                                    ->label('Décidée le')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('-'),
                                TextEntry::make('valid_until')
                                    ->label("Valable jusqu'au")
                                    ->date('d/m/Y')
                                    ->placeholder('-'),
                                TextEntry::make('reviewer.name')
                                    ->label('Évaluateur')
                                    ->placeholder('-')
                                    ->visible(fn (): bool => Filament::getCurrentPanel()?->getId() === 'admin'),
                                TextEntry::make('comment')
                                    ->label('Commentaire du comité')
                                    ->placeholder('-')
                                    ->columnSpanFull(),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->label('Créé le')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->label('Mis à jour le')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }
}
