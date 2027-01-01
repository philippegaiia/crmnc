<?php

namespace App\Filament\Resources\Memberships;

use App\Filament\Resources\Memberships\Pages\ListMemberships;
use App\Filament\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Resources\Memberships\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Memberships\Schemas\MembershipInfolist;
use App\Filament\Resources\Memberships\Tables\MembershipsTable;
use App\Models\Membership;
use App\Services\CompanyAccessService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Managed by the association in /admin; members only read their own in /portal.
 */
class MembershipResource extends Resource
{
    protected static ?string $model = Membership::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Relation';

    protected static ?string $modelLabel = 'adhésion';

    protected static ?string $pluralModelLabel = 'adhésions';

    public static function getNavigationLabel(): string
    {
        return Filament::getCurrentPanel()?->getId() === 'portal' ? 'Mon adhésion' : 'Adhésions';
    }

    public static function infolist(Schema $schema): Schema
    {
        return MembershipInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MembershipsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return app(CompanyAccessService::class)
            ->scopeToUserCompany(parent::getEloquentQuery(), Filament::auth()->user())
            ->with(['company', 'payments']);
    }

    public static function getRelations(): array
    {
        return [
            PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMemberships::route('/'),
            'view' => ViewMembership::route('/{record}'),
        ];
    }
}
