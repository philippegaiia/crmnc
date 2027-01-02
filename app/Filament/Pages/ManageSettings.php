<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Models\User;
use App\Services\SettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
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
        $association = $settings->association();

        $this->form->fill([
            'sla_days' => $settings->slaDays(),
            'total_tolerance' => $settings->totalTolerance(),
            'criteria' => $settings->criteria(),
            'membership_fee' => MembershipForm::frenchAmount($settings->membershipFee()),
            'membership_months' => $settings->membershipMonths(),
            'association_name' => $association['name'],
            'association_address' => $association['address'],
            'signatory_name' => $association['signatory_name'],
            'signatory_role' => $association['signatory_role'],
            'attestation_wording' => $association['wording'],
            'register_is_open' => $settings->isPublicRegisterOpen(),
            'register_text' => $settings->publicRegisterText(),
            'alert_days' => $settings->alertDays(),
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
                Section::make('Adhésions')
                    ->description('Ces valeurs servent aux nouvelles adhésions ; celles qui existent ne changent pas.')
                    ->schema([
                        TextInput::make('membership_fee')
                            ->label("Montant d'adhésion par défaut")
                            ->helperText('Proposé à la création, modifiable pour chaque société. Laissez vide pour ne rien proposer.')
                            ->inputMode('decimal')
                            ->mutateStateForValidationUsing(fn (mixed $state): mixed => is_string($state) ? str_replace([',', ' '], ['.', ''], $state) : $state)
                            ->rules(['numeric', 'decimal:0,2'])
                            ->minValue(0)
                            ->suffix('€'),
                        TextInput::make('membership_months')
                            ->label("Durée de l'adhésion")
                            ->integer()
                            ->minValue(1)
                            ->maxValue(24)
                            ->suffix('mois')
                            ->required(),
                    ])
                    ->columns(2),
                Section::make('Suivi')
                    ->schema([
                        TextInput::make('alert_days')
                            ->label('Alerter avant une échéance')
                            ->helperText("S'applique aux adhésions à renouveler, aux approbations, aux documents et aux dérogations. Ce qui vient d'expirer reste affiché pendant la même durée.")
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->suffix('jours')
                            ->required(),
                    ]),
                Section::make('Attestations')
                    ->description("L'adresse et le signataire sont nécessaires pour émettre une attestation. Celles déjà émises ne changent pas.")
                    ->schema([
                        TextInput::make('association_name')->label("Nom de l'association")->required()->maxLength(255)->columnSpanFull(),
                        Textarea::make('association_address')->label("Adresse de l'association")->maxLength(500)->rows(3)->columnSpanFull(),
                        TextInput::make('signatory_name')->label('Nom du signataire')->maxLength(255),
                        TextInput::make('signatory_role')->label('Fonction du signataire')->maxLength(255),
                        Textarea::make('attestation_wording')
                            ->label("Texte de l'attestation")
                            ->helperText("Texte provisoire, à faire valider par l'association et le comité.")
                            ->required()
                            ->maxLength(3000)
                            ->rows(4)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Registre public')
                    ->description("La page où chacun peut vérifier qu'un produit est enregistré. Tant qu'elle est fermée, seul le personnel de l'association peut la voir.")
                    ->schema([
                        Toggle::make('register_is_open')
                            ->label('Ouvrir le registre au public')
                            ->helperText("Affiche le nom, la ville, le site web et les produits attestés des adhérents à jour. Prévenez-les avant d'ouvrir."),
                        Textarea::make('register_text')
                            ->label('Texte explicatif')
                            ->helperText("Texte provisoire, à faire valider par l'association.")
                            ->required()
                            ->maxLength(1000)
                            ->rows(4),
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
