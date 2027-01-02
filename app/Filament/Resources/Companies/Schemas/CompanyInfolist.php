<?php

namespace App\Filament\Resources\Companies\Schemas;

use App\Enums\ActivityType;
use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Company;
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
                        TextEntry::make('is_listed_publicly')
                            ->label('Registre public')
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Affichée pendant l’adhésion' : 'Non affichée'),
                        TextEntry::make('commercial_status')->label('Statut commercial')->badge()->visible(fn (): bool => CompanyResource::showsInternalDetails()),
                        TextEntry::make('address')
                            ->label('Adresse')
                            ->state(fn (Company $record): string => implode(', ', $record->addressLines()))
                            ->placeholder('-'),
                        TextEntry::make('email')->label('E-mail')->placeholder('-'),
                        TextEntry::make('phone')->label('Téléphone')->placeholder('-'),
                        TextEntry::make('website')->label('Site web')->placeholder('-'),
                        TextEntry::make('notes_internal')->label('Notes internes')->placeholder('-')->columnSpanFull()->visible(fn (): bool => CompanyResource::showsInternalDetails()),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Derniers faits marquants')
                    ->visible(fn (): bool => CompanyResource::showsInternalDetails())
                    ->schema(array_map(
                        fn (ActivityType $type): TextEntry => TextEntry::make('last_'.$type->value)
                            ->label($type->getLabel())
                            ->state(fn (Company $record): ?string => $record->lastDoneOn($type)?->format('d/m/Y'))
                            ->placeholder('Jamais'),
                        [ActivityType::MarketingKitSent, ActivityType::BacklinkChecked, ActivityType::BookletParticipation],
                    ))
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
