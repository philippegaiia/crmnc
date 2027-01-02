<?php

namespace App\Filament\Resources\Attestations;

use App\Filament\Resources\Attestations\Pages\ListAttestations;
use App\Filament\Resources\Attestations\Pages\ViewAttestation;
use App\Filament\Resources\Attestations\Schemas\AttestationInfolist;
use App\Filament\Resources\Attestations\Tables\AttestationsTable;
use App\Models\Attestation;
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
 * Issued from a company or membership page; members read and download their own in /portal.
 */
class AttestationResource extends Resource
{
    protected static ?string $model = Attestation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Certification';

    protected static ?string $modelLabel = 'attestation';

    protected static ?string $pluralModelLabel = 'attestations';

    protected static ?string $recordTitleAttribute = 'number';

    public static function getNavigationLabel(): string
    {
        return Filament::getCurrentPanel()?->getId() === 'portal' ? 'Mes attestations' : 'Attestations';
    }

    public static function infolist(Schema $schema): Schema
    {
        return AttestationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AttestationsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return app(CompanyAccessService::class)
            ->scopeToUserCompany(parent::getEloquentQuery(), Filament::auth()->user())
            ->with(['company', 'replacement']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAttestations::route('/'),
            'view' => ViewAttestation::route('/{record}'),
        ];
    }
}
