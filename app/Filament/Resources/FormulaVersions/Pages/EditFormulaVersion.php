<?php

namespace App\Filament\Resources\FormulaVersions\Pages;

use App\Filament\Concerns\SavesFormBeforeSubmitting;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\FormulaReadinessService;
use App\Services\FormulaVersionSubmissionService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class EditFormulaVersion extends EditRecord
{
    use SavesFormBeforeSubmitting;

    protected static string $resource = FormulaVersionResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    public function getTitle(): string
    {
        return 'Modifier '.$this->version()->displayName();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('submit')
                ->label('Soumettre la formule')
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn (): bool => $this->currentUser()?->can('submit', $this->version()) ?? false)
                ->disabled(fn (): bool => ! $this->savedVersionIsReady())
                ->tooltip(fn (): ?string => $this->savedVersionIsReady()
                    ? null
                    : "La formule n'est pas prête : voir la préparation à la soumission")
                ->requiresConfirmation()
                ->modalHeading('Soumettre la formule au comité')
                ->modalDescription('Après soumission, la composition ne pourra plus être modifiée. Une correction passera par une nouvelle version.')
                ->modalSubmitActionLabel('Soumettre')
                ->action(function (Action $action, FormulaVersionSubmissionService $submissions): void {
                    $submitter = $this->currentUser();

                    if (! $submitter instanceof User) {
                        abort(403);
                    }

                    $this->saveFormOrCancel($action);

                    try {
                        $submitted = $submissions->submit($this->version(), $submitter);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->title('La formule ne peut pas être soumise')
                            ->body(implode("\n", Arr::flatten($exception->errors())))
                            ->danger()
                            ->send();

                        $action->cancel();

                        return;
                    }

                    Notification::make()->title('Formule soumise au comité')->success()->send();

                    $this->redirect(FormulaVersionResource::getUrl('view', ['record' => $submitted]));
                }),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    private function version(): FormulaVersion
    {
        $record = $this->getRecord();

        if (! $record instanceof FormulaVersion) {
            abort(404);
        }

        return $record;
    }

    private function currentUser(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Readiness of the saved version; unsaved form edits are saved, then re-checked, when submitting.
     */
    private function savedVersionIsReady(): bool
    {
        $savedVersion = FormulaVersion::query()->whereKey($this->version()->getKey())->first();

        return $savedVersion instanceof FormulaVersion
            && app(FormulaReadinessService::class)->assess($savedVersion)['is_ready'];
    }
}
