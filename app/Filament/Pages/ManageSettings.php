<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class ManageSettings extends Page
{
    protected string $view = 'filament.pages.manage-settings';

    protected static ?string $slug = 'parametres';

    protected static ?string $title = 'Paramètres';

    protected static ?string $navigationLabel = 'Paramètres';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return SettingsService::canManage($user instanceof User ? $user : null);
    }

    public function mount(SettingsService $settings): void
    {
        $this->form->fill([
            'sla_days' => $settings->slaDays(),
            'total_tolerance' => $settings->totalTolerance(),
            'criteria' => $settings->criteria(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Formules')
                    ->schema([
                        TextInput::make('total_tolerance')
                            ->label('Tolérance sur le total à 100 %')
                            ->helperText('Écart accepté, en points de pourcentage. Avec 0,01, un total de 99,99 % est accepté.')
                            ->mutateStateForValidationUsing(fn (mixed $state): mixed => is_string($state) ? str_replace(',', '.', $state) : $state)
                            ->inputMode('decimal')
                            ->rules(['numeric', 'decimal:0,4'])
                            ->minValue(0)
                            ->maxValue(1)
                            ->suffix('points')
                            ->required(),
                    ]),
                Section::make('Évaluation')
                    ->description("Les évaluations déjà commencées gardent leur délai et leur grille d'origine.")
                    ->schema([
                        TextInput::make('sla_days')
                            ->label("Délai d'évaluation")
                            ->helperText('Jours calendaires, à partir du moment où le dossier est déclaré complet.')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->suffix('jours')
                            ->required(),
                        Repeater::make('criteria')
                            ->label("Grille d'évaluation")
                            ->helperText('Grille provisoire, à remplacer par celle du comité scientifique.')
                            ->schema([
                                TextInput::make('label')->label('Critère')->required()->maxLength(255)->distinct()->columnSpan(3),
                                Toggle::make('is_required')->label('Obligatoire')->default(true)->inline(false),
                            ])
                            ->columns(4)
                            ->minItems(1)
                            ->required()
                            ->addActionLabel('Ajouter un critère'),
                    ]),
            ]);
    }

    public function save(SettingsService $settings): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $settings->update($this->form->getState(), $user);

        Notification::make()->title('Paramètres enregistrés')->success()->send();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')->label('Enregistrer')->action('save'),
        ];
    }
}
