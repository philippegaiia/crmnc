<?php

namespace App\Filament\Resources\IngredientReviews\Schemas;

use App\Enums\LabIngredientStatus;
use App\Enums\OrganicCertificationStatus;
use App\Models\Document;
use App\Models\IngredientReview;
use App\Services\LabIngredientStatusService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Review screen: the frozen submission, the exact reviewed documents and the ingredient's current status side by side.
 */
class IngredientReviewInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Soumission')
                    ->schema([
                        TextEntry::make('labIngredient.company.legal_name')->label('Société'),
                        TextEntry::make('submitter.name')->label('Soumise par'),
                        TextEntry::make('submitted_at')->label('Soumise le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('status')->label('Statut')->badge(),
                        TextEntry::make('reviewer.name')->label('Évaluateur')->placeholder('-'),
                        TextEntry::make('decision')->label('Décision')->badge()->placeholder('-'),
                        TextEntry::make('decided_at')->label('Décidée le')->dateTime('d/m/Y H:i')->placeholder('-'),
                        TextEntry::make('valid_until')->label('Valable jusqu\'au')->date('d/m/Y')->placeholder('-'),
                        TextEntry::make('comment')->label('Commentaire')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Ingrédient soumis (figé)')
                    ->description('Informations telles que soumises par l\'adhérent ; elles ne changent pas si l\'ingrédient est modifié ensuite.')
                    ->schema([
                        TextEntry::make('submission_snapshot.commercial_name')->label('Nom commercial'),
                        TextEntry::make('submission_snapshot.ingredient_ref.display_name')->label('Ingrédient générique'),
                        TextEntry::make('submission_snapshot.ingredient_ref.normalized_inci')->label('INCI'),
                        TextEntry::make('submission_snapshot.supplier.legal_name')->label('Fournisseur'),
                        TextEntry::make('submission_snapshot.supplier_reference')->label('Référence fournisseur')->placeholder('-'),
                        TextEntry::make('submission_snapshot.grade')->label('Grade')->placeholder('-'),
                        TextEntry::make('submission_snapshot.organic_certification_status')
                            ->label('Statut biologique')
                            ->formatStateUsing(fn (?string $state): string => OrganicCertificationStatus::tryFrom((string) $state)?->getLabel() ?? '-'),
                        TextEntry::make('submission_snapshot.organic_content_percentage')
                            ->label('Part biologique certifiée')
                            ->suffix(' %')
                            ->placeholder('-'),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Documents examinés')
                    ->schema([
                        RepeatableEntry::make('reviewed_documents')
                            ->label('Documents examinés')
                            ->hiddenLabel()
                            ->state(fn (IngredientReview $record): array => $record->reviewedDocuments()->all())
                            ->schema([
                                TextEntry::make('type')->label('Type')->badge(),
                                TextEntry::make('original_name')
                                    ->label('Fichier')
                                    ->url(fn (Document $record): string => Storage::disk('local')->temporaryUrl(
                                        $record->file_path,
                                        now()->addMinutes(5),
                                    ))
                                    ->openUrlInNewTab(),
                                TextEntry::make('issuer')->label('Émetteur')->placeholder('-'),
                                TextEntry::make('valid_from')->label('Valide du')->date('d/m/Y')->placeholder('-'),
                                TextEntry::make('valid_until')->label('Valide jusqu\'au')->date('d/m/Y')->placeholder('-'),
                                TextEntry::make('control_status')->label('Statut actuel du document')->badge(),
                            ])
                            ->columns(3),
                    ])
                    ->columnSpanFull(),
                Section::make('Statut actuel de l\'ingrédient')
                    ->schema([
                        TextEntry::make('current_ingredient_status')
                            ->label('Statut de validation')
                            ->badge()
                            ->state(fn (IngredientReview $record): LabIngredientStatus => app(LabIngredientStatusService::class)->status($record->labIngredient))
                            ->hint(fn (IngredientReview $record): ?string => app(LabIngredientStatusService::class)->hasChangedSinceApproval($record->labIngredient)
                                ? 'Modifié depuis l\'approbation : à soumettre de nouveau'
                                : null)
                            ->hintColor('danger'),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
