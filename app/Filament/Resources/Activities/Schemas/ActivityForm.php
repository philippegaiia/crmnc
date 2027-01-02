<?php

namespace App\Filament\Resources\Activities\Schemas;

use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Filament\Resources\Activities\Tables\ActivitiesTable;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Product;
use App\Services\ActivityService;
use App\Services\ParisCalendar;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class ActivityForm
{
    /**
     * @return array<Component>
     */
    public static function done(?Company $company): array
    {
        return self::fields($company, [self::type(), self::doneOn()]);
    }

    /**
     * @return array<Component>
     */
    public static function task(?Company $company, ?Activity $task = null): array
    {
        return self::fields($company, [
            self::type(),
            self::plannedOn(),
            self::owner($task?->owner_id),
            ...($task === null ? [] : [
                Select::make('status')
                    ->label('Statut')
                    ->options(collect(ActivityStatus::open())->mapWithKeys(fn (ActivityStatus $status): array => [$status->value => $status->getLabel()])->all())
                    ->selectablePlaceholder(false)
                    ->required(),
            ]),
        ]);
    }

    public static function type(): Select
    {
        return Select::make('type')->label('Type')->options(ActivityType::class)->required();
    }

    public static function doneOn(): DatePicker
    {
        return DatePicker::make('done_on')
            ->label('Date')
            ->default(fn (): string => ParisCalendar::today()->toDateString())
            ->maxDate(fn (): string => ParisCalendar::today()->toDateString())
            ->required();
    }

    public static function plannedOn(): DatePicker
    {
        return DatePicker::make('planned_on')->label('À faire pour le')->required();
    }

    public static function owner(?int $currentOwnerId = null): Select
    {
        return Select::make('owner_id')
            ->label('Responsable')
            ->options(fn (): array => ActivityService::possibleOwners($currentOwnerId)->orderBy('name')->pluck('name', 'id')->all())
            ->default(fn (): int|string|null => auth()->id())
            ->required();
    }

    public static function comment(): Textarea
    {
        return Textarea::make('comment')->label('Commentaire')->helperText("Visible de l'équipe seulement.")->rows(3)->maxLength(5000);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fillFrom(Activity $activity): array
    {
        return [
            ...$activity->only(['contact_id', 'product_id', 'owner_id', 'campaign', 'comment']),
            'type' => $activity->type->value,
            'status' => $activity->status->value,
            'planned_on' => $activity->planned_on?->toDateString(),
            'done_on' => $activity->done_on?->toDateString(),
        ];
    }

    /**
     * @param  array<Component>  $main
     * @return array<Component>
     */
    private static function fields(?Company $company, array $main): array
    {
        $companyId = fn (Get $get): ?int => $company === null ? (filled($get('company_id')) ? (int) $get('company_id') : null) : $company->id;

        return [
            ...($company === null ? [
                Select::make('company_id')
                    ->label('Société')
                    ->options(fn (): array => Company::query()->orderBy('legal_name')->pluck('legal_name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('contact_id', null);
                        $set('product_id', null);
                    })
                    ->required(),
            ] : []),
            Grid::make(2)->schema([
                ...$main,
                Select::make('contact_id')
                    ->label('Contact')
                    ->options(fn (Get $get): array => Contact::query()->where('company_id', $companyId($get))->orderBy('last_name')->get()
                        ->mapWithKeys(fn (Contact $contact): array => [$contact->getKey() => $contact->first_name.' '.$contact->last_name])->all()),
                Select::make('product_id')
                    ->label('Produit')
                    ->options(fn (Get $get): array => Product::query()->where('company_id', $companyId($get))->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('campaign')->label('Campagne')->datalist(fn (): array => array_values(ActivitiesTable::campaigns()))->maxLength(255),
            ]),
            self::comment(),
        ];
    }
}
