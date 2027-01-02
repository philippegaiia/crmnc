<?php

namespace App\Filament\Resources\Memberships\Tables;

use App\Enums\MembershipPaymentStatus;
use App\Enums\MembershipStatus;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Models\Membership;
use App\Services\MembershipPaymentStatusService;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class MembershipsTable
{
    public static function configure(Table $table): Table
    {
        $payments = app(MembershipPaymentStatusService::class);

        return $table
            ->defaultSort('starts_on', 'desc')
            ->emptyStateHeading('Aucune adhésion')
            ->columns([
                TextColumn::make('company.legal_name')->label('Société')->searchable()->sortable(),
                TextColumn::make('starts_on')->label('Du')->date('d/m/Y')->sortable(),
                TextColumn::make('ends_on')->label('Au')->date('d/m/Y')->sortable(),
                TextColumn::make('current_status')
                    ->label('Statut')
                    ->badge()
                    ->state(fn (Membership $record): MembershipStatus => $record->currentStatus()),
                TextColumn::make('amount_due')->label('Montant dû')->money('EUR', locale: 'fr')->sortable(),
                TextColumn::make('received')
                    ->label('Encaissé')
                    ->state(fn (Membership $record): float => $payments->netCents($record) / 100)
                    ->money('EUR', locale: 'fr'),
                TextColumn::make('payment_status')
                    ->label('Règlement')
                    ->badge()
                    ->state(fn (Membership $record): MembershipPaymentStatus => $payments->status($record)),
            ])
            ->filters([
                SelectFilter::make('status')->label('Statut enregistré')->options([
                    MembershipStatus::Pending->value => MembershipStatus::Pending->getLabel(),
                    MembershipStatus::Active->value => MembershipStatus::Active->getLabel(),
                    MembershipStatus::Terminated->value => MembershipStatus::Terminated->getLabel(),
                ]),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Afficher')
                    ->icon(Heroicon::Eye)
                    ->url(fn (Membership $record): string => MembershipResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
