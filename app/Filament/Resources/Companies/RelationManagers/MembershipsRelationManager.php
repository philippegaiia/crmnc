<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Concerns\RunsModalServiceActions;
use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Filament\Resources\Memberships\Tables\MembershipsTable;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\MembershipService;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MembershipsRelationManager extends RelationManager
{
    use RunsModalServiceActions;

    protected static string $relationship = 'memberships';

    protected static ?string $title = 'Adhésions';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $table = MembershipsTable::configure($table)
            ->modelLabel('adhésion')
            ->pluralModelLabel('adhésions')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['company', 'payments']))
            ->searchable(false)
            ->filters([])
            ->headerActions([
                Action::make('createMembership')
                    ->label('Nouvelle adhésion')
                    ->authorize('create', Membership::class)
                    ->modalSubmitActionLabel("Créer l'adhésion")
                    ->schema(fn (): array => MembershipForm::create($this->company()))
                    ->action(fn (array $data, Action $action, MembershipService $memberships) => $this->runModalServiceAction(
                        $action,
                        fn (User $user): Membership => $memberships->create($this->company(), $user, $data),
                        'Adhésion créée',
                    )),
            ]);

        $table->getColumn('company.legal_name')?->hidden();

        return $table;
    }

    private function company(): Company
    {
        $record = $this->getOwnerRecord();

        if (! $record instanceof Company) {
            abort(404);
        }

        return $record;
    }
}
