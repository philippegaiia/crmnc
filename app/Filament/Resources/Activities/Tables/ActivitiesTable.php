<?php

namespace App\Filament\Resources\Activities\Tables;

use App\Enums\ActivityNature;
use App\Enums\ActivityType;
use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Activity;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ActivitiesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort(self::openFirst(...))
            ->emptyStateHeading('Rien à afficher')
            ->columns([
                TextColumn::make('date')
                    ->label('Date')
                    ->state(fn (Activity $record): ?string => ($record->done_on ?? $record->planned_on)?->format('d/m/Y'))
                    ->color(fn (Activity $record): ?string => $record->isLate() ? 'danger' : null)
                    ->description(fn (Activity $record): ?string => $record->isLate() ? 'En retard' : null),
                TextColumn::make('nature')->label('Nature')->badge(),
                TextColumn::make('type')->label('Type')->description(fn (Activity $record): ?string => $record->campaign),
                TextColumn::make('company.legal_name')
                    ->label('Société')
                    ->searchable()
                    ->url(fn (Activity $record): string => CompanyResource::getUrl('view', ['record' => $record->company_id])),
                TextColumn::make('contact')
                    ->label('Contact')
                    ->state(fn (Activity $record): ?string => $record->contact === null ? null : $record->contact->first_name.' '.$record->contact->last_name)
                    ->description(fn (Activity $record): ?string => $record->product?->name)
                    ->placeholder('-'),
                TextColumn::make('comment')->label('Commentaire')->limit(80)->tooltip(fn (Activity $record): ?string => $record->comment)->wrap()->searchable()->placeholder('-'),
                TextColumn::make('owner.name')->label('Responsable')->placeholder('-'),
                TextColumn::make('status')->label('Statut')->badge(),
            ])
            ->filters([
                SelectFilter::make('nature')->label('Nature')->options(ActivityNature::class),
                SelectFilter::make('type')->label('Type')->options(ActivityType::class)->multiple(),
                SelectFilter::make('campaign')
                    ->label('Campagne')
                    ->options(fn (): array => self::campaigns()),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function campaigns(): array
    {
        return Activity::query()->whereNotNull('campaign')->distinct()->orderBy('campaign')->pluck('campaign', 'campaign')->all();
    }

    /**
     * Tasks still to do, the most urgent first, then what was done, the latest first.
     *
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    private static function openFirst(Builder $query): Builder
    {
        return $query
            ->orderByRaw("CASE WHEN status IN ('a_faire', 'en_cours') THEN planned_on ELSE '9999-12-31' END")
            ->orderByDesc('done_on')
            ->orderByDesc('id');
    }
}
