<?php

namespace App\Filament\Resources\FormulaEvaluations;

use App\Filament\Resources\FormulaEvaluations\Pages\ListFormulaEvaluations;
use App\Filament\Resources\FormulaEvaluations\Pages\ViewFormulaEvaluation;
use App\Filament\Resources\FormulaEvaluations\Schemas\FormulaEvaluationInfolist;
use App\Filament\Resources\FormulaEvaluations\Tables\FormulaEvaluationsTable;
use App\Models\FormulaEvaluation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Evaluation queue and screen (BUILD_SPEC §8 "Formula evaluation"). Admin panel only.
 */
class FormulaEvaluationResource extends Resource
{
    protected static ?string $model = FormulaEvaluation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Certification';

    protected static ?string $navigationLabel = 'Évaluations de formules';

    protected static ?string $modelLabel = 'évaluation de formule';

    protected static ?string $pluralModelLabel = 'évaluations de formules';

    public static function infolist(Schema $schema): Schema
    {
        return FormulaEvaluationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FormulaEvaluationsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['formulaVersion.formula.company', 'evaluator']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFormulaEvaluations::route('/'),
            'view' => ViewFormulaEvaluation::route('/{record}'),
        ];
    }
}
