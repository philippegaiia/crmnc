<?php

namespace App\Filament\Resources\FormulaVersions\Pages;

use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\FormulaVersionCreationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewFormulaVersion extends ViewRecord
{
    protected static string $resource = FormulaVersionResource::class;

    public function getTitle(): string
    {
        return $this->version()->displayName();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newVersion')
                ->label('Nouvelle version')
                ->icon('heroicon-o-document-duplicate')
                ->visible(fn (): bool => $this->currentUser()?->can('createVersion', $this->version()) ?? false)
                ->requiresConfirmation()
                ->modalDescription('La nouvelle version reprend la composition de cette version ; vous pourrez la corriger avant de la soumettre.')
                ->action(function (FormulaVersionCreationService $versions): void {
                    $user = $this->currentUser();

                    if (! $user instanceof User) {
                        abort(403);
                    }

                    $source = $this->version();
                    $draft = $versions->createDraft($source->formula, $user, copyFrom: $source);

                    Notification::make()->title('Nouvelle version créée')->success()->send();
                    $this->redirect(FormulaVersionResource::getUrl('edit', ['record' => $draft]));
                }),
            EditAction::make(),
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
}
