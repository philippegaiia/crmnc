<?php

namespace App\Filament\Resources\Companies\Schemas;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CompanyInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Société')
                    ->schema([
                        TextEntry::make('legal_name')->label('Raison sociale'),
                        TextEntry::make('usual_name')->label("Nom d'usage")->placeholder('-'),
                        TextEntry::make('member')
                            ->label('Adhésion')
                            ->badge()
                            ->state(fn (Company $record): string => $record->isActiveMember() ? 'Adhérent actif' : "Pas d'adhésion active")
                            ->color(fn (string $state): string => $state === 'Adhérent actif' ? 'success' : 'gray'),
                        TextEntry::make('commercial_status')->label('Statut commercial')->badge()->visible(fn (): bool => self::isStaff()),
                        TextEntry::make('address')
                            ->label('Adresse')
                            ->state(fn (Company $record): string => implode(', ', $record->addressLines()))
                            ->placeholder('-'),
                        TextEntry::make('email')->label('E-mail')->placeholder('-'),
                        TextEntry::make('phone')->label('Téléphone')->placeholder('-'),
                        TextEntry::make('website')->label('Site web')->placeholder('-'),
                        TextEntry::make('notes_internal')->label('Notes internes')->placeholder('-')->columnSpanFull()->visible(fn (): bool => self::isStaff()),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    private static function isStaff(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role !== UserRole::Adherent;
    }
}
