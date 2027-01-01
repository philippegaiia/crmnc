<?php

namespace App\Filament\Resources\FormulaEvaluations\Schemas;

use App\Enums\EvaluationStatus;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Services\DerogationCoverageService;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationSlaService;
use App\Services\FormulaReadinessService;
use App\Services\LabIngredientStatusService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Number;

class FormulaEvaluationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dossier')
                    ->schema([
                        TextEntry::make('formulaVersion.formula.company.legal_name')->label('Société'),
                        TextEntry::make('formulaVersion.formula.internal_code')
                            ->label('Formule')
                            ->formatStateUsing(fn (string $state, FormulaEvaluation $record): string => $state.' · v'.$record->formulaVersion->version_number),
                        TextEntry::make('workflow_status')->label('Statut')->badge(),
                        TextEntry::make('evaluator.name')->label('Évaluateur')->placeholder('-'),
                        TextEntry::make('received_at')->label('Reçu le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('complete_at')->label('Complet le')->dateTime('d/m/Y H:i')->placeholder('-'),
                        TextEntry::make('due_at')->label('Échéance')->dateTime('d/m/Y H:i')->placeholder('Démarre quand le dossier est complet'),
                        TextEntry::make('remaining_time')
                            ->label('Temps restant')
                            ->state(fn (FormulaEvaluation $record): ?string => self::remaining($record))
                            ->placeholder('-'),
                        TextEntry::make('suspended_time')
                            ->label('Temps suspendu')
                            ->state(fn (FormulaEvaluation $record): string => self::duration(app(FormulaEvaluationSlaService::class)->suspendedSeconds($record))),
                        TextEntry::make('status_comment')
                            ->label('Demande en cours')
                            ->visible(fn (FormulaEvaluation $record): bool => filled($record->status_comment) && $record->workflow_status !== EvaluationStatus::Decided)
                            ->columnSpanFull(),
                        TextEntry::make('formulaVersion.version_note')->label("Note de l'adhérent")->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Décision')
                    ->visible(fn (FormulaEvaluation $record): bool => $record->decision !== null)
                    ->schema([
                        TextEntry::make('decision')->label('Décision')->badge(),
                        TextEntry::make('decided_at')->label('Décidée le')->dateTime('d/m/Y H:i')->placeholder('Date inconnue'),
                        TextEntry::make('decidedBy.name')->label('Par')->placeholder('Inconnu'),
                        TextEntry::make('summary')->label('Synthèse')->placeholder('-')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make("Ce qui empêche l'acceptation")
                    ->visible(fn (FormulaEvaluation $record): bool => $record->workflow_status === EvaluationStatus::UnderStudy)
                    ->schema([
                        TextEntry::make('blockers')
                            ->label("Ce qui empêche l'acceptation")
                            ->hiddenLabel()
                            ->state(fn (FormulaEvaluation $record): array => app(FormulaEvaluationDecisionService::class)->acceptanceBlockers($record))
                            ->listWithLineBreaks()
                            ->placeholder('Rien : la formule peut être acceptée.'),
                    ])
                    ->columnSpanFull(),
                Section::make('Composition')
                    ->schema([
                        RepeatableEntry::make('composition')
                            ->label('Composition')
                            ->hiddenLabel()
                            ->state(fn (FormulaEvaluation $record): array => $record->formulaVersion->lines()
                                ->with(['ingredient', 'labIngredient.latestReview', 'labIngredient.documents', 'labIngredient.derogations'])
                                ->get()
                                ->all())
                            ->table([
                                TableColumn::make('Ingrédient générique')->wrapHeader(),
                                TableColumn::make('Ingrédient du laboratoire')->wrapHeader(),
                                TableColumn::make('%')->width('6rem'),
                                TableColumn::make('Couverture'),
                            ])
                            ->schema([
                                TextEntry::make('ingredient.display_name'),
                                TextEntry::make('labIngredient.commercial_name')->placeholder('-'),
                                TextEntry::make('percentage')
                                    ->formatStateUsing(fn (mixed $state): string => Number::format((float) $state, precision: 0, maxPrecision: 4, locale: 'fr').' %'),
                                TextEntry::make('coverage')
                                    ->state(fn (FormulaLine $record): array => array_filter([self::coverage($record), self::derogationTerms($record)]))
                                    ->listWithLineBreaks()
                                    ->color(fn (FormulaLine $record): string => app(FormulaReadinessService::class)->isIngredientCovered($record) ? 'success' : 'danger'),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make('Grille')
                    ->description(fn (FormulaEvaluation $record): string => 'Version '.$record->grid_version.' de la grille, telle que copiée à la réception du dossier.')
                    ->schema([
                        RepeatableEntry::make('checks')
                            ->label('Grille')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Critère'),
                                TableColumn::make('Obligatoire'),
                                TableColumn::make('Résultat'),
                                TableColumn::make('Commentaire'),
                            ])
                            ->schema([
                                TextEntry::make('criterion'),
                                TextEntry::make('is_required')->formatStateUsing(fn (bool $state): string => $state ? 'Oui' : 'Non'),
                                TextEntry::make('result')->badge()->placeholder('Sans réponse'),
                                TextEntry::make('comment')->placeholder('-'),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make('Autres versions de cette formule')
                    ->schema([
                        RepeatableEntry::make('previous_evaluations')
                            ->label('Autres versions de cette formule')
                            ->hiddenLabel()
                            ->state(fn (FormulaEvaluation $record): array => FormulaEvaluation::query()
                                ->with('formulaVersion')
                                ->whereKeyNot($record->getKey())
                                ->whereHas('formulaVersion', fn ($versions) => $versions->where('formula_id', $record->formulaVersion->formula_id))
                                ->latest('received_at')
                                ->get()
                                ->all())
                            ->placeholder('Aucune autre évaluation pour cette formule.')
                            ->schema([
                                TextEntry::make('formulaVersion.version_number')->label('Version')->prefix('v'),
                                TextEntry::make('workflow_status')->label('Statut')->badge(),
                                TextEntry::make('decision')->label('Décision')->badge()->placeholder('-'),
                                TextEntry::make('summary')->label('Synthèse')->placeholder('-'),
                            ])
                            ->columns(4),
                    ])
                    ->collapsed()
                    ->columnSpanFull(),
            ]);
    }

    private static function coverage(FormulaLine $line): string
    {
        if ($line->labIngredient !== null && app(LabIngredientStatusService::class)->hasValidApproval($line->labIngredient)) {
            return 'Ingrédient approuvé';
        }

        $derogation = app(DerogationCoverageService::class)->coveringDerogation($line);

        return $derogation === null
            ? app(FormulaReadinessService::class)->lineIssue($line)['message'] ?? 'Non couvert'
            : 'Dérogation : '.$derogation->scope->getLabel();
    }

    /**
     * What the committee agreed to, when the line relies on a derogation rather than an approval.
     */
    private static function derogationTerms(FormulaLine $line): ?string
    {
        if ($line->labIngredient === null || app(LabIngredientStatusService::class)->hasValidApproval($line->labIngredient)) {
            return null;
        }

        $derogation = app(DerogationCoverageService::class)->coveringDerogation($line);

        return $derogation === null ? null : implode(' — ', array_filter([$derogation->reason, $derogation->conditions]));
    }

    private static function remaining(FormulaEvaluation $evaluation): ?string
    {
        $seconds = app(FormulaEvaluationSlaService::class)->remainingSeconds($evaluation);

        return match (true) {
            $seconds === null => null,
            $seconds < 0 => 'En retard de '.self::duration(-$seconds),
            default => self::duration($seconds),
        };
    }

    private static function duration(int $seconds): string
    {
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);

        return "{$days} j {$hours} h";
    }
}
