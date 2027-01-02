<?php

namespace App\Filament\Resources\Attestations\Schemas;

use App\Enums\DerogationScope;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use Carbon\CarbonImmutable;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AttestationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Attestation')
                    ->description("Données figées à l'émission.")
                    ->schema([
                        TextEntry::make('number')->label('Numéro'),
                        TextEntry::make('status')->label('Statut')->badge(),
                        TextEntry::make('snapshot.company.legal_name')->label('Société'),
                        TextEntry::make('validity')
                            ->label('Validité')
                            ->state(fn (Attestation $record): string => 'du '.$record->valid_from->format('d/m/Y').' au '.$record->valid_until->format('d/m/Y')),
                        TextEntry::make('issued_at')->label('Émise le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('issuedBy.name')->label('Par'),
                        TextEntry::make('replaced.number')
                            ->label('Remplace')
                            ->visible(fn (Attestation $record): bool => $record->replaces_id !== null)
                            ->url(fn (Attestation $record): string => AttestationResource::getUrl('view', ['record' => $record->replaces_id])),
                        TextEntry::make('replacement_reason')->label('Motif du remplacement')->visible(fn (Attestation $record): bool => $record->replaces_id !== null),
                        TextEntry::make('replacement.number')
                            ->label('Remplacée par')
                            ->visible(fn (Attestation $record): bool => $record->replacement !== null)
                            ->url(fn (Attestation $record): string => AttestationResource::getUrl('view', ['record' => $record->replacement])),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Révocation')
                    ->visible(fn (Attestation $record): bool => $record->revoked_at !== null)
                    ->schema([
                        TextEntry::make('revoked_at')->label('Révoquée le')->dateTime('d/m/Y H:i'),
                        TextEntry::make('revokedBy.name')->label('Par'),
                        TextEntry::make('revocation_reason')->label('Motif')->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
                Section::make('Produits attestés')
                    ->schema([
                        RepeatableEntry::make('products')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Produit'),
                                TableColumn::make('Catégorie'),
                                TableColumn::make('Formule'),
                                TableColumn::make('Décision'),
                            ])
                            ->schema([
                                TextEntry::make('name')
                                    ->hiddenLabel()
                                    ->state(fn (AttestationProduct $record): string => $record->snapshot['name'])
                                    ->helperText(fn (AttestationProduct $record): string => $record->snapshot['brand']
                                        .(filled($record->snapshot['white_label_client']) ? ' · pour '.$record->snapshot['white_label_client'] : '')),
                                TextEntry::make('category')->hiddenLabel()->state(fn (AttestationProduct $record): string => $record->snapshot['category'] ?? '-'),
                                TextEntry::make('formula')->hiddenLabel()->state(fn (AttestationProduct $record): string => $record->snapshot['formula_code'].' · v'.$record->snapshot['formula_version']),
                                TextEntry::make('decision')
                                    ->hiddenLabel()
                                    ->state(fn (AttestationProduct $record): string => $record->decisionLabel())
                                    ->helperText(fn (AttestationProduct $record): ?string => self::derogationDetails($record)),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function derogationDetails(AttestationProduct $product): ?string
    {
        $details = array_map(
            fn (array $derogation): string => $derogation['ingredient'].' ('.(DerogationScope::tryFrom($derogation['scope'])?->getLabel() ?? $derogation['scope'])
                .', '.($derogation['expires_at'] === null ? 'permanente' : "jusqu'au ".CarbonImmutable::parse($derogation['expires_at'])->format('d/m/Y')).')',
            $product->snapshot['derogations'],
        );

        return $details === [] ? null : implode(' ; ', $details);
    }
}
