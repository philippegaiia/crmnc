<?php

namespace App\Filament\Resources\Memberships\Pages;

use App\Filament\Concerns\RunsModalServiceActions;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\MembershipService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListMemberships extends ListRecords
{
    use RunsModalServiceActions;

    protected static string $resource = MembershipResource::class;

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
