<?php

namespace App\Filament\Resources\Memberships\Schemas;

use App\Models\Company;
use App\Models\Membership;
use App\Services\MembershipService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;

class MembershipForm
{
    /**
     * @return array<Component>
     */
    public static function create(?Company $company = null): array
    {
        $memberships = app(MembershipService::class);

        return [
            ...($company === null ? [
                Select::make('company_id')
                    ->label('Société')
                    ->options(fn (): array => Company::query()->orderBy('legal_name')->pluck('legal_name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set) use ($memberships): void {
                        $selected = Company::query()->whereKey($state)->first();
                        $set('starts_on', $selected === null ? null : $memberships->proposedStart($selected)->toDateString());
                    })
                    ->required(),
            ] : []),
            self::startsOn()->default($company === null ? null : $memberships->proposedStart($company)->toDateString()),
            self::amountDue()->default(self::frenchAmount($memberships->defaultFee())),
        ];
    }

    public static function startsOn(): DatePicker
    {
        return DatePicker::make('starts_on')
            ->label('Date de début')
            ->helperText('La date de fin est calculée avec la durée définie dans Paramètres.')
            ->required();
    }

    public static function amountDue(): TextInput
    {
        return self::amount('amount_due')->label('Montant dû');
    }

    public static function amount(string $name): TextInput
    {
        return TextInput::make($name)
            ->inputMode('decimal')
            ->suffix('€')
            ->required()
            ->maxLength(20);
    }

    public static function frenchAmount(?string $amount): ?string
    {
        return $amount === null ? null : str_replace('.', ',', $amount);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fillFrom(Membership $membership): array
    {
        return [
            'starts_on' => $membership->starts_on->toDateString(),
            'amount_due' => self::frenchAmount($membership->amount_due),
        ];
    }
}
