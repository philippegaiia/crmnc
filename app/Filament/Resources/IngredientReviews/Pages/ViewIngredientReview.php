<?php

namespace App\Filament\Resources\IngredientReviews\Pages;

use App\Enums\IngredientReviewStatus;
use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\Derogations\Schemas\DerogationForm;
use App\Filament\Resources\IngredientReviews\IngredientReviewResource;
use App\Models\Derogation;
use App\Models\IngredientReview;
use App\Models\User;
use App\Services\DerogationService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ViewIngredientReview extends ViewRecord
{
    use RunsServiceActions;

    protected static string $resource = IngredientReviewResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('startReview')
                ->label('Démarrer la revue')
                ->icon('heroicon-o-play')
                ->color('gray')
                ->visible(fn (): bool => $this->canDecide() && $this->review()->status === IngredientReviewStatus::Submitted)
                ->action(fn (Action $action): mixed => $this->decide(
                    $action,
                    fn (IngredientReviewDecisionService $decisions, User $reviewer): IngredientReview => $decisions->startReview($this->review(), $reviewer),
                    'Revue démarrée',
                )),
            Action::make('requestInformation')
                ->label('Demander des informations')
                ->icon('heroicon-o-question-mark-circle')
                ->color('warning')
                ->visible(fn (): bool => $this->canDecide() && $this->review()->isOpen())
                ->schema([
                    Textarea::make('comment')
                        ->label('Informations demandées')
                        ->required()
                        ->maxLength(5000)
                        ->rows(4),
                ])
                ->action(fn (array $data, Action $action): mixed => $this->decide(
                    $action,
                    fn (IngredientReviewDecisionService $decisions, User $reviewer): IngredientReview => $decisions->requestInformation($this->review(), $reviewer, (string) $data['comment']),
                    'Informations demandées à l\'adhérent',
                )),
            Action::make('approve')
                ->label('Approuver')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->canDecide() && $this->review()->isOpen())
                ->schema([
                    DatePicker::make('valid_until')
                        ->label('Valable jusqu\'au')
                        ->helperText('Proposée à partir de la première échéance des documents examinés ; laisser vide pour une approbation sans échéance.')
                        ->default(fn (): ?string => $this->proposedValidUntil())
                        ->minDate(today()),
                    Textarea::make('comment')
                        ->label('Commentaire (facultatif)')
                        ->maxLength(5000)
                        ->rows(3),
                ])
                ->action(fn (array $data, Action $action): mixed => $this->decide(
                    $action,
                    fn (IngredientReviewDecisionService $decisions, User $reviewer): IngredientReview => $decisions->approve(
                        $this->review(),
                        $reviewer,
                        filled($data['valid_until'] ?? null) ? Carbon::parse($data['valid_until']) : null,
                        $data['comment'] ?? null,
                    ),
                    'Ingrédient approuvé',
                )),
            Action::make('refuse')
                ->label('Refuser')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->canDecide() && $this->review()->isOpen())
                ->schema([
                    Textarea::make('comment')
                        ->label('Motif du refus')
                        ->required()
                        ->maxLength(5000)
                        ->rows(4),
                ])
                ->action(fn (array $data, Action $action): mixed => $this->decide(
                    $action,
                    fn (IngredientReviewDecisionService $decisions, User $reviewer): IngredientReview => $decisions->refuse($this->review(), $reviewer, (string) $data['comment']),
                    'Ingrédient refusé',
                )),
            Action::make('grantDerogation')
                ->label('Accorder une dérogation')
                ->icon('heroicon-o-shield-exclamation')
                ->color('gray')
                ->visible(fn (): bool => $this->userCan('grant', Derogation::class))
                ->modalDescription("L'ingrédient reste non approuvé ; seul l'usage choisi est autorisé.")
                ->schema(fn (): array => DerogationForm::fields($this->review()->labIngredient))
                ->action(fn (array $data, Action $action, DerogationService $derogations) => $this->runServiceAction(
                    $action,
                    fn (User $user): Derogation => $derogations->grant(
                        $this->review()->labIngredient,
                        $user,
                        $data,
                        app(IngredientReviewSubmissionService::class)->fingerprintForSnapshot($this->review()->submission_snapshot),
                    ),
                    'Dérogation accordée',
                )),
        ];
    }

    private function review(): IngredientReview
    {
        $record = $this->getRecord();

        if (! $record instanceof IngredientReview) {
            abort(404);
        }

        return $record;
    }

    /**
     * Earliest reviewed-document expiry, unless it has already passed (the evaluator then chooses a date).
     */
    private function proposedValidUntil(): ?string
    {
        $expiry = $this->review()->earliestReviewedDocumentExpiry();

        return $expiry !== null && $expiry->greaterThanOrEqualTo(today()) ? $expiry->toDateString() : null;
    }

    private function canDecide(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('decide', $this->review());
    }

    /**
     * Run a decision through the service and report the outcome; service rejections become danger notifications.
     *
     * @param  Closure(IngredientReviewDecisionService, User): IngredientReview  $decision
     */
    private function decide(Action $action, Closure $decision, string $successTitle): null
    {
        $reviewer = Filament::auth()->user();

        if (! $reviewer instanceof User) {
            abort(403);
        }

        try {
            $this->record = $decision(app(IngredientReviewDecisionService::class), $reviewer);
        } catch (ValidationException $exception) {
            Notification::make()
                ->title(Arr::first(Arr::flatten($exception->errors())) ?? 'Action impossible.')
                ->danger()
                ->send();

            $this->record = $this->review()->refresh();
            $action->cancel();
        }

        Notification::make()->title($successTitle)->success()->send();

        return null;
    }
}
