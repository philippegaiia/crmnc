<?php

namespace App\Filament\Resources\Attestations\Tables;

use App\Enums\AttestationStatus;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Models\Attestation;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AttestationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('issued_at', 'desc')
            ->emptyStateHeading('Aucune attestation')
            ->emptyStateDescription("Une attestation s'émet depuis une adhésion active.")
            ->columns([
                TextColumn::make('number')->label('Numéro')->searchable()->sortable(),
                TextColumn::make('company.legal_name')->label('Société')->searchable(),
                TextColumn::make('status')->label('Statut')->badge(),
                TextColumn::make('issued_at')->label('Émise le')->dateTime('d/m/Y')->sortable(),
                TextColumn::make('valid_until')->label("Valable jusqu'au")->date('d/m/Y')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label('Statut')->options(AttestationStatus::class),
            ])
            ->recordActions([
                self::downloadAction(),
                Action::make('open')
                    ->label('Afficher')
                    ->icon(Heroicon::Eye)
                    ->url(fn (Attestation $record): string => AttestationResource::getUrl('view', ['record' => $record])),
            ]);
    }

    public static function downloadAction(): Action
    {
        return Action::make('download')
            ->label('Télécharger')
            ->icon(Heroicon::ArrowDownTray)
            ->authorize('download')
            ->url(fn (Attestation $record): string => route('attestations.download', $record));
    }
}
