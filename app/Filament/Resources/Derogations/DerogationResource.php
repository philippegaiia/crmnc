<?php

namespace App\Filament\Resources\Derogations;

use App\Filament\Resources\Derogations\Pages\ListDerogations;
use App\Filament\Resources\Derogations\Pages\ViewDerogation;
use App\Filament\Resources\Derogations\Schemas\DerogationInfolist;
use App\Filament\Resources\Derogations\Tables\DerogationsTable;
use App\Models\Derogation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Derogations granted from the ingredient review screen. Admin panel only.
 */
class DerogationResource extends Resource
{
    protected static ?string $model = Derogation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static string|UnitEnum|null $navigationGroup = 'Certification';

    protected static ?string $navigationLabel = 'Dérogations';

    protected static ?string $modelLabel = 'dérogation';

    protected static ?string $pluralModelLabel = 'dérogations';

    public static function infolist(Schema $schema): Schema
    {
        return DerogationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DerogationsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'labIngredient.company',
            'formulaVersion.formula',
            'formulaLine.version.formula',
            'product',
            'grantedBy',
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDerogations::route('/'),
            'view' => ViewDerogation::route('/{record}'),
        ];
    }
}
