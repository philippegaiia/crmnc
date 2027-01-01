<?php

namespace App\Filament\Resources\Memberships\Pages;

use App\Enums\MembershipStatus;
use App\Filament\Concerns\IssuesAttestations;
use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Models\Membership;
use App\Models\User;
use App\Services\MembershipActivationService;
use App\Services\MembershipService;
use App\Services\ParisCalendar;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Livewire\Attributes\On;

class ViewMembership extends ViewRecord
{
    use IssuesAttestations;
    use RunsServiceActions;

    public const string PAYMENTS_CHANGED = 'membership-payments-changed';

    protected static string $resource = MembershipResource::class;

    public function getTitle(): string
    {
        return (string) $this->membership()->company?->legal_name;
    }

    public function getSubheading(): string
    {
        return 'Adhésion '.$this->membership()->periodLabel();
    }

    #[On(self::PAYMENTS_CHANGED)]
    public function showPaymentChanges(): void
    {
        $this->refreshRecordDisplay();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activate')
                ->label('Activer')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->canActOn(MembershipStatus::Pending))
                ->requiresConfirmation()
                ->modalDescription("Les dates seront fixées. Le règlement reste suivi à part et n'est pas exigé.")
                ->action(fn (Action $action, MembershipActivationService $activation) => $this->runServiceAction(
                    $action,
                    fn (User $user): Membership => $activation->activate($this->membership(), $user),
                    'Adhésion activée',
                )),
            $this->issueAttestationAction(fn (): Membership => $this->membership()),
            ActionGroup::make([
                Action::make('editMembership')
                    ->label(fn (): string => $this->membership()->status === MembershipStatus::Pending ? 'Modifier' : 'Corriger le montant dû')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (): bool => $this->canActOn(MembershipStatus::Pending, MembershipStatus::Active))
                    ->modalSubmitActionLabel('Enregistrer')
                    ->fillForm(fn (): array => MembershipForm::fillFrom($this->membership()))
                    ->schema(fn (): array => $this->membership()->status === MembershipStatus::Pending
                        ? [MembershipForm::startsOn()->helperText('La durée convenue à la création est conservée.'), MembershipForm::amountDue()]
                        : [MembershipForm::amountDue()])
                    ->action(fn (array $data, Action $action, MembershipService $memberships) => $this->runModalServiceAction(
                        $action,
                        fn (User $user): Membership => $memberships->update($this->membership(), $user, $data),
                        'Adhésion modifiée',
                    )),
                Action::make('terminate')
                    ->label('Résilier')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => $this->canActOn(MembershipStatus::Active))
                    ->modalDescription('Cette action est définitive. Une attestation déjà émise reste valable tant que vous ne la révoquez pas.')
                    ->modalSubmitActionLabel("Résilier l'adhésion")
                    ->schema([
                        DatePicker::make('terminated_on')->label('Date de résiliation')->default(fn (): string => ParisCalendar::today()->toDateString())->required(),
                        Textarea::make('termination_reason')->label('Motif')->helperText("L'adhérent verra ce motif.")->required()->maxLength(5000)->rows(3),
                    ])
                    ->action(fn (array $data, Action $action, MembershipActivationService $activation) => $this->runModalServiceAction(
                        $action,
                        fn (User $user): Membership => $activation->terminate($this->membership(), $user, $data['terminated_on'], (string) $data['termination_reason']),
                        'Adhésion résiliée',
                    )),
                Action::make('deleteMembership')
                    ->label('Supprimer')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => $this->userCan('delete', $this->membership()))
                    ->requiresConfirmation()
                    ->action(function (Action $action, MembershipService $memberships): void {
                        $user = auth()->user();
                        abort_unless($user instanceof User, 403);
                        $memberships->delete($this->membership(), $user);
                        $action->redirect(MembershipResource::getUrl());
                    }),
            ])
                ->label('Autres actions')
                ->button()
                ->color('gray')
                ->dropdownWidth(Width::ExtraSmall),
        ];
    }

    private function canActOn(MembershipStatus ...$statuses): bool
    {
        return in_array($this->membership()->status, $statuses, true) && $this->userCan('update', $this->membership());
    }

    private function membership(): Membership
    {
        $record = $this->getRecord();

        if (! $record instanceof Membership) {
            abort(404);
        }

        return $record;
    }
}
