<?php

namespace App\Filament\Resources\Derogations\Schemas;

use App\Enums\DerogationScope;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Services\ParisCalendar;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;

/**
 * Fields of the « Accorder une dérogation » modal, limited to records of the ingredient's company.
 */
class DerogationForm
{
    /**
     * @return array<Component>
     */
    public static function fields(LabIngredient $ingredient): array
    {
        return [
            Select::make('scope')
                ->label('Portée')
                ->options(DerogationScope::class)
                ->helperText('Une dérogation limitée à un produit ne débloque pas la soumission de la formule.')
                ->required()
                ->live(),
            Select::make('formula_version_id')
                ->label('Version de formule')
                ->options(fn (): array => FormulaVersion::query()
                    ->with('formula')
                    ->whereHas('lines', fn (Builder $lines): Builder => $lines->where('lab_ingredient_id', $ingredient->getKey()))
                    ->get()
                    ->mapWithKeys(fn (FormulaVersion $version): array => [$version->getKey() => $version->formula->internal_code.' · v'.$version->version_number])
                    ->all())
                ->visible(fn (Get $get): bool => self::isScope($get, DerogationScope::Version))
                ->searchable()
                ->required(),
            Select::make('formula_line_id')
                ->label('Ligne de formule')
                ->options(fn (): array => FormulaLine::query()
                    ->with('version.formula')
                    ->where('lab_ingredient_id', $ingredient->getKey())
                    ->get()
                    ->mapWithKeys(fn (FormulaLine $line): array => [$line->getKey() => $line->version->formula->internal_code.' · v'.$line->version->version_number.' · ligne '.($line->position ?? '-').' ('.(float) $line->percentage.' %)'])
                    ->all())
                ->visible(fn (Get $get): bool => self::isScope($get, DerogationScope::Line))
                ->searchable()
                ->required(),
            Select::make('product_id')
                ->label('Produit')
                ->options(fn (): array => Product::query()->where('company_id', $ingredient->company_id)->orderBy('name')->pluck('name', 'id')->all())
                ->visible(fn (Get $get): bool => self::isScope($get, DerogationScope::Product))
                ->searchable()
                ->required(),
            Textarea::make('reason')->label('Motif')->helperText("L'adhérent verra le motif et les conditions.")->required()->maxLength(5000)->rows(3),
            Textarea::make('conditions')->label('Conditions')->maxLength(5000)->rows(2),
            DatePicker::make('effective_from')->label('À partir du')->default(ParisCalendar::today()->toDateString())->minDate(ParisCalendar::today())->required(),
            Toggle::make('is_permanent')->label('Permanente')->live(),
            DatePicker::make('expires_at')
                ->label("Jusqu'au")
                ->hidden(fn (Get $get): bool => (bool) $get('is_permanent'))
                ->afterOrEqual('effective_from')
                ->required(),
        ];
    }

    private static function isScope(Get $get, DerogationScope $scope): bool
    {
        $state = $get('scope');

        return $state === $scope || $state === $scope->value;
    }
}
