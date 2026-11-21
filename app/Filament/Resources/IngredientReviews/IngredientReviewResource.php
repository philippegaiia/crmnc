<?php

namespace App\Filament\Resources\IngredientReviews;

use App\Filament\Resources\IngredientReviews\Pages\ListIngredientReviews;
use App\Filament\Resources\IngredientReviews\Pages\ViewIngredientReview;
use App\Filament\Resources\IngredientReviews\Schemas\IngredientReviewInfolist;
use App\Filament\Resources\IngredientReviews\Tables\IngredientReviewsTable;
use App\Models\IngredientReview;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Evaluator queue for laboratory ingredient reviews (BUILD_SPEC §8 "Ingredient-review queue"). Admin panel only.
 */
class IngredientReviewResource extends Resource
{
    protected static ?string $model = IngredientReview::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Certification';

    protected static ?string $navigationLabel = "Revues d'ingrédients";

    protected static ?string $modelLabel = "revue d'ingrédient";

    protected static ?string $pluralModelLabel = "revues d'ingrédients";

    public static function infolist(Schema $schema): Schema
    {
        return IngredientReviewInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IngredientReviewsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['labIngredient.company', 'reviewer', 'submitter']);
    }

    /**
     * Keep only reviews that are still their ingredient's latest submission, so answered requests leave the open tabs.
     *
     * @param  Builder<IngredientReview>  $query
     * @return Builder<IngredientReview>
     */
    public static function scopeToLatestReviews(Builder $query): Builder
    {
        return $query->whereIn(
            $query->getModel()->getQualifiedKeyName(),
            IngredientReview::query()->selectRaw('max(id)')->groupBy('lab_ingredient_id'),
        );
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIngredientReviews::route('/'),
            'view' => ViewIngredientReview::route('/{record}'),
        ];
    }
}
