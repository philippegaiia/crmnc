<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\Activities\Schemas\ActivityForm;
use App\Models\Activity;
use App\Models\Company;
use App\Models\User;
use App\Services\ActivityService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * Buttons to record what was done and to follow tasks, on the company page and in the general list.
 */
trait ManagesActivities
{
    use RunsModalServiceActions;

    /**
     * Called once a change is saved.
     */
    abstract private function afterActivityChange(): void;

    /**
     * @param  Closure(User): Activity  $change
     */
    private function saveActivity(Action $action, Closure $change, string $successTitle): void
    {
        $this->runModalServiceAction($action, $change, $successTitle);
        $this->afterActivityChange();
    }

    /**
     * @param  Closure(array<string, mixed>): Company  $company
     * @return array<Action>
     */
    private function activityCreationActions(?Company $owner, Closure $company): array
    {
        return [
            Action::make('recordActivity')
                ->label('Noter une activité')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('gray')
                ->authorize('create', Activity::class)
                ->modalSubmitActionLabel('Enregistrer')
                ->schema(fn (): array => ActivityForm::done($owner))
                ->action(fn (array $data, Action $action, ActivityService $activities) => $this->saveActivity(
                    $action,
                    fn (User $user): Activity => $activities->record($company($data), $user, $data),
                    'Activité enregistrée',
                )),
            Action::make('planTask')
                ->label('Ajouter une tâche')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->authorize('create', Activity::class)
                ->modalSubmitActionLabel('Ajouter')
                ->schema(fn (): array => ActivityForm::task($owner))
                ->action(fn (array $data, Action $action, ActivityService $activities) => $this->saveActivity(
                    $action,
                    fn (User $user): Activity => $activities->plan($company($data), $user, $data),
                    'Tâche ajoutée',
                )),
        ];
    }

    /**
     * @return array<Action|ActionGroup>
     */
    private function activityRecordActions(): array
    {
        return [
            Action::make('completeTask')
                ->label('Terminer')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (Activity $record): bool => $record->isOpen())
                ->authorize('update')
                ->modalHeading('Terminer la tâche')
                ->modalSubmitActionLabel('Terminer')
                ->fillForm(fn (Activity $record): array => [
                    'done_on' => ActivityForm::doneOn()->getDefaultState(),
                    'comment' => $record->comment,
                    'owner_id' => auth()->id(),
                    'type' => $record->type->value,
                ])
                ->schema([
                    ActivityForm::doneOn(),
                    ActivityForm::comment(),
                    Checkbox::make('plan_next')->label('Prévoir la suite')->live(),
                    Grid::make(2)
                        ->visible(fn (Get $get): bool => (bool) $get('plan_next'))
                        ->schema([ActivityForm::type(), ActivityForm::plannedOn(), ActivityForm::owner()]),
                ])
                ->action(fn (array $data, Activity $record, Action $action, ActivityService $activities) => $this->saveActivity(
                    $action,
                    fn (User $user): Activity => $activities->complete(
                        $record,
                        $user,
                        ['done_on' => $data['done_on'], 'comment' => $data['comment'] ?? null],
                        ($data['plan_next'] ?? false) ? array_intersect_key($data, array_flip(['type', 'planned_on', 'owner_id'])) : null,
                    ),
                    'Tâche terminée',
                )),
            ActionGroup::make([
                Action::make('editActivity')
                    ->label('Modifier')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (Activity $record): bool => $record->isOpen() || $record->done_on !== null)
                    ->authorize('update')
                    ->modalSubmitActionLabel('Enregistrer')
                    ->fillForm(fn (Activity $record): array => ActivityForm::fillFrom($record))
                    ->schema(fn (Activity $record): array => $record->isOpen()
                        ? ActivityForm::task($record->company, $record)
                        : ActivityForm::done($record->company))
                    ->action(fn (array $data, Activity $record, Action $action, ActivityService $activities) => $this->saveActivity(
                        $action,
                        fn (User $user): Activity => $activities->update($record, $user, $data),
                        'Modification enregistrée',
                    )),
                Action::make('cancelTask')
                    ->label('Annuler la tâche')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->visible(fn (Activity $record): bool => $record->isOpen())
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->modalCancelActionLabel('Fermer')
                    ->action(fn (Activity $record, Action $action, ActivityService $activities) => $this->saveActivity(
                        $action,
                        fn (User $user): Activity => $activities->cancel($record, $user),
                        'Tâche annulée',
                    )),
                DeleteAction::make()->after(fn () => $this->afterActivityChange()),
            ]),
        ];
    }
}
