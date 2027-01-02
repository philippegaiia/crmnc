<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Enums\CompanyCommercialStatus;
use App\Filament\Concerns\RunsModalServiceActions;
use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\RelationManagers\ActivitiesRelationManager;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyStatusService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\On;

class ViewCompany extends ViewRecord
{
    use RunsModalServiceActions;
    use RunsServiceActions;

    public const string STATUS_CHANGED = 'company-status-changed';

    protected static string $resource = CompanyResource::class;

    #[On(ActivitiesRelationManager::ACTIVITIES_CHANGED)]
    public function showActivityChanges(): void
    {
        $this->refreshRecordDisplay();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('changeStatus')
                ->label('Changer le statut')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('changeStatus')
                ->modalSubmitActionLabel('Enregistrer')
                ->schema([
                    Select::make('status')
                        ->label('Nouveau statut')
                        ->options(fn (): array => collect(CompanyCommercialStatus::cases())
                            ->reject(fn (CompanyCommercialStatus $status): bool => $status === $this->company()->commercial_status)
                            ->mapWithKeys(fn (CompanyCommercialStatus $status): array => [$status->value => $status->getLabel()])
                            ->all())
                        ->live()
                        ->required(),
                    Textarea::make('reason')
                        ->label('Motif')
                        ->required(fn (Get $get): bool => CompanyStatusService::requiresReason(
                            $this->company()->commercial_status,
                            CompanyCommercialStatus::tryFrom((string) $get('status')),
                        ))
                        ->maxLength(5000)
                        ->rows(3),
                ])
                ->action(function (array $data, Action $action, CompanyStatusService $statuses): void {
                    $this->runModalServiceAction(
                        $action,
                        fn (User $user): Company => $statuses->change($this->company(), $user, CompanyCommercialStatus::from($data['status']), $data['reason'] ?? null),
                        'Statut modifié',
                    );
                    $this->dispatch(self::STATUS_CHANGED);
                }),
            EditAction::make(),
        ];
    }

    private function company(): Company
    {
        $record = $this->getRecord();
        abort_unless($record instanceof Company, 404);

        return $record;
    }
}
