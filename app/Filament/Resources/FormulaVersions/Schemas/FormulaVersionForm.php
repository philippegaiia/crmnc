<?php

namespace App\Filament\Resources\FormulaVersions\Schemas;

use App\Filament\Resources\LabIngredients\Schemas\LabIngredientForm;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CompanyAccessService;
use App\Services\FormulaReadinessService;
use App\Services\LabIngredientCreationService;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

class FormulaVersionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Version')
                    ->schema([
                        Select::make('formula_id')->label('Formule')
                            ->relationship('formula', 'internal_code', modifyQueryUsing: fn (Builder $query): Builder => app(CompanyAccessService::class)->scopeToUserCompany($query, Filament::auth()->user()))
                            ->required()->searchable()->preload()->disabledOn('edit'),
                        TextInput::make('version_number')->label('Version')->numeric()->disabled()->hiddenOn('create'),
                        Textarea::make('version_note')->label('Note')->columnSpanFull(),
                    ])->columns(2)->columnSpanFull(),
                Section::make('Composition')
                    ->schema([
                        Repeater::make('lines')
                            ->label('Ingrédients')
                            ->relationship()
                            ->schema([
                                Select::make('ingredient_ref_id')
                                    ->label('Ingrédient générique')
                                    ->relationship('ingredient', 'display_name')
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(fn (Set $set): mixed => $set('lab_ingredient_id', null))
                                    ->columnSpan(2),
                                Select::make('lab_ingredient_id')
                                    ->label('Ingrédient laboratoire')
                                    ->relationship(
                                        'labIngredient',
                                        'commercial_name',
                                        modifyQueryUsing: fn (Builder $query, Get $get, ?FormulaLine $record): Builder => $query
                                            ->where('company_id', self::lineCompanyId($get, $record))
                                            ->where('ingredient_ref_id', $get('ingredient_ref_id')),
                                    )
                                    ->getOptionLabelFromRecordUsing(fn (LabIngredient $record): string => collect([
                                        $record->commercial_name,
                                        $record->supplier_reference,
                                        $record->grade,
                                    ])->filter()->join(' · '))
                                    ->searchable(['commercial_name', 'supplier_reference'])
                                    ->preload()
                                    ->helperText('Facultatif : les ingrédients soumis ou en cours de validation restent sélectionnables. Un nouvel ingrédient créé ici est soumis au comité avec ses documents.')
                                    ->createOptionForm([
                                        Select::make('supplier_id')
                                            ->label('Fournisseur')
                                            ->options(fn (): array => Supplier::query()->where('is_active', true)->orderBy('legal_name')->pluck('legal_name', 'id')->all())
                                            ->searchable()
                                            ->preload()
                                            ->required(),
                                        TextInput::make('commercial_name')->label('Nom commercial')->required()->maxLength(255),
                                        TextInput::make('supplier_reference')->label('Référence fournisseur')->maxLength(255),
                                        TextInput::make('grade')->label('Grade')->maxLength(255),
                                        ...LabIngredientForm::organicFields(isPreselected: false),
                                        Textarea::make('notes')->label('Notes')->columnSpanFull(),
                                        Repeater::make('documents')
                                            ->label('Documents justificatifs')
                                            ->helperText('Au moins une fiche technique ou un certificat : l\'ingrédient est soumis au comité dès sa création.')
                                            ->schema(LabIngredientForm::documentFields(preventFilePathTampering: true))
                                            ->columns(2)
                                            ->minItems(1)
                                            ->required()
                                            ->addActionLabel('Ajouter un document')
                                            ->columnSpanFull(),
                                    ])
                                    ->createOptionUsing(function (array $data, Get $get, ?FormulaLine $record): int {
                                        $submitter = Filament::auth()->user();

                                        if (! $submitter instanceof User) {
                                            throw new AuthorizationException;
                                        }

                                        $documents = array_values($data['documents'] ?? []);
                                        unset($data['documents']);

                                        try {
                                            return app(LabIngredientCreationService::class)->createAndSubmit(
                                                [
                                                    ...$data,
                                                    'company_id' => self::lineCompanyId($get, $record) ?? throw new ModelNotFoundException,
                                                    'ingredient_ref_id' => $get('ingredient_ref_id'),
                                                ],
                                                $documents,
                                                $submitter,
                                            )->getKey();
                                        } catch (ValidationException $exception) {
                                            Notification::make()
                                                ->title(Arr::first(Arr::flatten($exception->errors())) ?? 'Création impossible.')
                                                ->danger()
                                                ->send();

                                            throw new Halt;
                                        }
                                    })
                                    ->columnSpan(3),
                                TextInput::make('percentage')
                                    ->label('%')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->suffix('%')
                                    ->live(onBlur: true)
                                    ->columnSpan(2),
                            ])->addActionLabel('Ajouter un ingrédient')->columns(7)->orderColumn('position')->columnSpanFull(),
                        TextEntry::make('formula_total')
                            ->label('Total de la formule')
                            ->state(fn (Get $get): string => Number::format(
                                self::percentageTotal($get->array('lines')),
                                precision: 0,
                                maxPrecision: 4,
                                locale: 'fr',
                            ).' %')
                            ->badge()
                            ->color(fn (Get $get): string => match (true) {
                                self::isWithinTolerance(self::percentageTotal($get->array('lines'))) => 'success',
                                self::percentageTotal($get->array('lines')) > 100 => 'danger',
                                default => 'warning',
                            })
                            ->columnSpanFull(),
                    ])->columnSpanFull(),
                Section::make('Préparation à la soumission')
                    ->description('Contrôle de la version enregistrée. Enregistrez vos modifications pour mettre à jour ce contrôle.')
                    ->visible(fn (?FormulaVersion $record): bool => $record?->exists === true)
                    ->schema([
                        TextEntry::make('readiness_checks')
                            ->label('Contrôles')
                            ->state(fn (?FormulaVersion $record): array => $record === null ? [] : collect(self::readiness($record)['checks'])
                                ->map(fn (array $check): string => ($check['passed'] ? '✓ ' : '✗ ').$check['label'].' — '.$check['detail'])
                                ->all())
                            ->listWithLineBreaks(),
                        TextEntry::make('readiness_line_issues')
                            ->label('Lignes à compléter')
                            ->state(fn (?FormulaVersion $record): array => $record === null ? [] : collect(self::readiness($record)['line_issues'])
                                ->map(fn (array $issue): string => 'Ligne '.($issue['position'] ?? '-').' — '.$issue['ingredient'].' : '.$issue['message'])
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('Aucune ligne bloquante.'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Resolve the line's company through the user's accessible formulas only.
     */
    private static function lineCompanyId(Get $get, ?FormulaLine $record): ?int
    {
        $formulaId = $record?->version->formula_id ?? $get('../../formula_id');

        if (blank($formulaId)) {
            return null;
        }

        $companyId = app(CompanyAccessService::class)
            ->scopeToUserCompany(Formula::query(), Filament::auth()->user())
            ->whereKey($formulaId)
            ->value('company_id');

        return $companyId === null ? null : (int) $companyId;
    }

    /**
     * Readiness of the saved version (BUILD_SPEC §8: precise blocking messages).
     *
     * @return array{is_ready: bool, total: float, checks: list<array{key: string, label: string, passed: bool, detail: string}>, line_issues: list<array{position: int|null, ingredient: string, message: string}>}
     */
    private static function readiness(FormulaVersion $version): array
    {
        $savedVersion = FormulaVersion::query()->whereKey($version->getKey())->first() ?? $version;

        return app(FormulaReadinessService::class)->assess($savedVersion);
    }

    private static function isWithinTolerance(float $total): bool
    {
        return round(abs($total - 100), 4) <= app(SettingsService::class)->totalTolerance();
    }

    /** @param array<array-key, mixed> $lines */
    private static function percentageTotal(array $lines): float
    {
        $total = 0.0;

        foreach ($lines as $line) {
            if (is_array($line)) {
                $total += (float) ($line['percentage'] ?? 0);
            }
        }

        return $total;
    }
}
