<?php

namespace App\Filament\Resources\Companies;

use App\Enums\UserRole;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Filament\Resources\Companies\RelationManagers\ActivitiesRelationManager;
use App\Filament\Resources\Companies\RelationManagers\AttestationsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\MembershipsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\StatusHistoryRelationManager;
use App\Filament\Resources\Companies\Schemas\CompanyForm;
use App\Filament\Resources\Companies\Schemas\CompanyInfolist;
use App\Filament\Resources\Companies\Tables\CompaniesTable;
use App\Models\Company;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'legal_name';

    protected static ?string $modelLabel = 'société';

    protected static ?string $pluralModelLabel = 'sociétés';

    protected static string|UnitEnum|null $navigationGroup = 'Relation';

    public static function form(Schema $schema): Schema
    {
        return CompanyForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CompanyInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CompaniesTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Filament::auth()->user();
        $query = parent::getEloquentQuery();

        if (! $user instanceof User) {
            return $query->whereKey(null);
        }

        if ($user->role === UserRole::Adherent) {
            return $query->whereKey($user->company_id);
        }

        return $query;
    }

    /**
     * Commercial follow-up and internal notes are for staff only; members see their own company without them.
     */
    public static function showsInternalDetails(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role !== UserRole::Adherent;
    }

    public static function getRelations(): array
    {
        return [
            ActivitiesRelationManager::class,
            ContactsRelationManager::class,
            MembershipsRelationManager::class,
            AttestationsRelationManager::class,
            StatusHistoryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'create' => CreateCompany::route('/create'),
            'view' => ViewCompany::route('/{record}'),
            'edit' => EditCompany::route('/{record}/edit'),
        ];
    }
}
