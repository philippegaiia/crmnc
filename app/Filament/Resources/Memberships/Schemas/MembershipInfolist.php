<?php

namespace App\Filament\Resources\Memberships\Schemas;

use App\Enums\MembershipPaymentStatus;
use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Services\MembershipPaymentStatusService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class MembershipInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $payments = app(MembershipPaymentStatusService::class);

        return $schema
            ->components([
                Section::make('Adhésion')
                    ->schema([
                        TextEntry::make('company.legal_name')->label('Société'),
                        TextEntry::make('current_status')
                            ->label('Statut')
                            ->badge()
                            ->state(fn (Membership $record): MembershipStatus => $record->currentStatus()),
                        TextEntry::make('starts_on')->label('Du')->date('d/m/Y'),
                        TextEntry::make('ends_on')->label('Au')->date('d/m/Y'),
                        TextEntry::make('activated_at')->label('Activée le')->dateTime('d/m/Y H:i')->placeholder('Pas encore activée'),
                        TextEntry::make('activatedBy.name')->label('Activée par')->placeholder('-'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Règlement')
                    ->description("Le règlement est indicatif : il n'active pas l'adhésion.")
                    ->schema([
                        TextEntry::make('amount_due')->label('Montant dû')->money('EUR', locale: 'fr'),
                        TextEntry::make('received')
                            ->label('Encaissé, net des remboursements')
                            ->state(fn (Membership $record): float => $payments->netCents($record) / 100)
                            ->money('EUR', locale: 'fr'),
                        TextEntry::make('payment_status')
                            ->label('Règlement')
                            ->badge()
                            ->state(fn (Membership $record): MembershipPaymentStatus => $payments->status($record)),
                        TextEntry::make('overpaid')
                            ->label('Trop-perçu')
                            ->state(fn (Membership $record): float => $payments->overpaidCents($record) / 100)
                            ->money('EUR', locale: 'fr')
                            ->visible(fn (Membership $record): bool => $payments->overpaidCents($record) > 0),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Résiliation')
                    ->visible(fn (Membership $record): bool => $record->terminated_on !== null)
                    ->schema([
                        TextEntry::make('terminated_on')->label('Résiliée le')->date('d/m/Y'),
                        TextEntry::make('terminatedBy.name')->label('Par'),
                        TextEntry::make('termination_reason')->label('Motif')->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }
}
