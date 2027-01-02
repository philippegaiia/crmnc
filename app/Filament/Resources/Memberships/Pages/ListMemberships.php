<?php

namespace App\Filament\Resources\Memberships\Pages;

use App\Filament\Concerns\HasFollowUpTabs;
use App\Filament\Concerns\RunsModalServiceActions;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\FollowUpService;
use App\Services\MembershipService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListMemberships extends ListRecords
{
    use HasFollowUpTabs;
    use RunsModalServiceActions;

    protected static string $resource = MembershipResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if (! $this->isStaff()) {
            return [];
        }

        $followUp = app(FollowUpService::class);

        return [
            'all' => Tab::make('Toutes'),
            'pending' => $this->followUpTab('En attente', $followUp->pendingMemberships(...), 'gray'),
            'renewals' => $this->followUpTab('À renouveler', $followUp->renewals(...), 'warning'),
            'unpaid' => $this->followUpTab('Solde à régler', $followUp->unpaidMemberships(...), 'warning'),
            'to_attest' => $this->followUpTab('Attestation à préparer', $followUp->attestationsToPrepare(...), 'info'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createMembership')
                ->label('Nouvelle adhésion')
                ->authorize('create', Membership::class)
                ->modalSubmitActionLabel("Créer l'adhésion")
                ->schema(fn (): array => MembershipForm::create())
                ->action(fn (array $data, Action $action, MembershipService $memberships) => $this->runModalServiceAction(
                    $action,
                    fn (User $user): Membership => $memberships->create(Company::query()->whereKey($data['company_id'])->firstOrFail(), $user, $data),
                    'Adhésion créée',
                )),
        ];
    }
}
