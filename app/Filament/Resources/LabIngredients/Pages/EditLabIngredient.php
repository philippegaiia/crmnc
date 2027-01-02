<?php

namespace App\Filament\Resources\LabIngredients\Pages;

use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Concerns\SavesFormBeforeSubmitting;
use App\Filament\Resources\LabIngredients\LabIngredientResource;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\IngredientReviewSubmissionService;
use App\Services\LabIngredientStatusService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditLabIngredient extends EditRecord
{
    use RunsServiceActions;
    use SavesFormBeforeSubmitting;

    protected static string $resource = LabIngredientResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('submitForReview')
                ->label('Soumettre pour revue')
                ->icon('heroicon-o-paper-airplane')
                ->requiresConfirmation()
                ->modalDescription('Les informations et documents actuels seront figés pour permettre leur contrôle.')
                ->visible(function (LabIngredientStatusService $statusService): bool {
                    if (! $this->record instanceof LabIngredient) {
                        return false;
                    }

                    return $statusService->status($this->record)->canBeSubmitted();
                })
                ->action(function (Action $action, IngredientReviewSubmissionService $submissionService): void {
                    $this->saveFormOrCancel($action);

                    $this->runServiceAction(
                        $action,
                        fn (User $user): IngredientReview => $submissionService->submit($this->ingredient(), $user),
                        'Ingrédient soumis pour revue',
                    );
                }),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    private function ingredient(): LabIngredient
    {
        $record = $this->getRecord();

        if (! $record instanceof LabIngredient) {
            abort(404);
        }

        return $record;
    }
}
