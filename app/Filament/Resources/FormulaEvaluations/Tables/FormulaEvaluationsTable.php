<?php

namespace App\Filament\Resources\FormulaEvaluations\Tables;

use App\Models\FormulaEvaluation;
use App\Services\FormulaEvaluationSlaService;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FormulaEvaluationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('received_at'))
            ->columns([
                TextColumn::make('formulaVersion.formula.internal_code')
                    ->label('Formule')
                    ->description(fn (FormulaEvaluation $record): string => 'Version '.$record->formulaVersion->version_number)
                    ->searchable(),
                TextColumn::make('formulaVersion.formula.company.legal_name')->label('Société')->searchable(),
                TextColumn::make('received_at')->label('Reçue le')->dateTime('d/m/Y')->sortable(),
                TextColumn::make('due_at')
                    ->label('Échéance')
                    ->dateTime('d/m/Y')
                    ->placeholder('Non démarrée')
                    ->color(fn (FormulaEvaluation $record): ?string => (app(FormulaEvaluationSlaService::class)->remainingSeconds($record) ?? 0) < 0 ? 'danger' : null)
                    ->sortable(),
                TextColumn::make('evaluator.name')->label('Évaluateur')->placeholder('-'),
                TextColumn::make('workflow_status')->label('Statut')->badge(),
                TextColumn::make('decision')->label('Décision')->badge()->placeholder('-'),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
