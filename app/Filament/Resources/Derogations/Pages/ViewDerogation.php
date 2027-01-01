<?php

namespace App\Filament\Resources\Derogations\Pages;

use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\Derogations\DerogationResource;
use App\Models\Derogation;
use App\Models\User;
use App\Services\DerogationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;

class ViewDerogation extends ViewRecord
{
    use RunsServiceActions;

    protected static string $resource = DerogationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('lift')
                ->label('Lever la dérogation')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->derogation()->lifted_at === null && $this->userCan('lift', $this->derogation()))
                ->modalDescription("L'usage ne sera plus autorisé dès maintenant. Cette action est définitive.")
                ->schema([
                    Textarea::make('lift_reason')->label('Motif de la levée')->required()->maxLength(5000)->rows(3),
                ])
                ->action(fn (array $data, Action $action, DerogationService $derogations) => $this->runServiceAction(
                    $action,
                    fn (User $user): Derogation => $derogations->lift($this->derogation(), $user, (string) $data['lift_reason']),
                    'Dérogation levée',
                )),
        ];
    }

    private function derogation(): Derogation
    {
        $record = $this->getRecord();

        if (! $record instanceof Derogation) {
            abort(404);
        }

        return $record;
    }
}
