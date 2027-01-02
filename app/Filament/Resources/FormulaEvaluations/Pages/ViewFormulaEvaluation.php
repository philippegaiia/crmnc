<?php

namespace App\Filament\Resources\FormulaEvaluations\Pages;

use App\Enums\EvaluationCheckResult;
use App\Enums\EvaluationStatus;
use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\FormulaEvaluations\FormulaEvaluationResource;
use App\Models\EvaluationCheck;
use App\Models\FormulaEvaluation;
use App\Models\User;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaEvaluationSlaService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;

class ViewFormulaEvaluation extends ViewRecord
{
    use RunsServiceActions;

    protected static string $resource = FormulaEvaluationResource::class;

    public function getTitle(): string
    {
        return $this->evaluation()->formulaVersion->displayName();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('markComplete')
                ->label('Dossier complet')
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::ToCheck, EvaluationStatus::Incomplete))
                ->requiresConfirmation()
                ->modalDescription("Le délai d'évaluation démarre maintenant.")
                ->action(fn (Action $action, FormulaEvaluationService $evaluations) => $this->runServiceAction(
                    $action,
                    fn (User $user): FormulaEvaluation => $evaluations->markComplete($this->evaluation(), $user),
                    'Étude démarrée',
                )),
            Action::make('markIncomplete')
                ->label('Dossier incomplet')
                ->icon('heroicon-o-exclamation-triangle')
                ->color('warning')
                ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::ToCheck))
                ->schema([self::textField('comment', 'Ce qui manque', "L'adhérent verra ce message.")])
                ->action(fn (array $data, Action $action, FormulaEvaluationService $evaluations) => $this->runServiceAction(
                    $action,
                    fn (User $user): FormulaEvaluation => $evaluations->markIncomplete($this->evaluation(), $user, (string) $data['comment']),
                    'Dossier marqué incomplet',
                )),
            Action::make('answerChecks')
                ->label('Remplir la grille')
                ->icon('heroicon-o-clipboard-document-check')
                ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::UnderStudy))
                ->modalWidth(Width::FourExtraLarge)
                ->modalSubmitActionLabel('Enregistrer')
                ->fillForm(fn (): array => $this->evaluation()->checks()->get()
                    ->mapWithKeys(fn (EvaluationCheck $check): array => ["check_{$check->getKey()}" => [
                        'result' => $check->result?->value,
                        'comment' => $check->comment,
                        'seen' => $check->answerHash(),
                    ]])
                    ->all())
                ->schema(fn (): array => $this->evaluation()->checks()->get()
                    ->map(fn (EvaluationCheck $check): Section => Section::make($check->criterion)
                        ->description($check->is_required ? null : 'Facultatif')
                        ->statePath("check_{$check->getKey()}")
                        ->schema([
                            Hidden::make('seen'),
                            Select::make('result')->label('Résultat')->options(EvaluationCheckResult::class)->placeholder('Sans réponse'),
                            Textarea::make('comment')->label('Commentaire')->rows(2)->maxLength(5000),
                        ])
                        ->columns(2)
                        ->compact())
                    ->all())
                ->action(fn (array $data, Action $action, FormulaEvaluationService $evaluations) => $this->runServiceAction(
                    $action,
                    fn (User $user): FormulaEvaluation => $evaluations->answerChecks(
                        $this->evaluation(),
                        $user,
                        collect($data)->mapWithKeys(fn (array $answer, string $key): array => [(int) substr($key, 6) => $answer])->all(),
                    ),
                    'Grille enregistrée',
                )),
            Action::make('resume')
                ->label("Reprendre l'étude")
                ->icon('heroicon-o-play')
                ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::Waiting))
                ->requiresConfirmation()
                ->action(fn (Action $action, FormulaEvaluationSlaService $sla) => $this->runServiceAction(
                    $action,
                    fn (User $user): FormulaEvaluation => $sla->resume($this->evaluation(), $user),
                    'Étude reprise',
                )),
            Action::make('accept')
                ->label('Accepter')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::UnderStudy))
                ->modalDescription('Cette décision est définitive. Une version déjà acceptée de cette formule sera marquée comme remplacée.')
                ->schema([self::textField('summary', 'Synthèse (facultative)', "L'adhérent verra ce message.", required: false)])
                ->action(fn (array $data, Action $action, FormulaEvaluationDecisionService $decisions) => $this->runServiceAction(
                    $action,
                    fn (User $user): FormulaEvaluation => $decisions->accept($this->evaluation(), $user, $data['summary'] ?? null),
                    'Formule acceptée',
                    'Cette formule ne peut pas encore être acceptée',
                )),
            ActionGroup::make([
                Action::make('pause')
                    ->label('Demander une information')
                    ->icon('heroicon-o-pause')
                    ->color('warning')
                    ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::UnderStudy))
                    ->modalDescription('Le délai est suspendu jusqu\'à la reprise.')
                    ->schema([self::textField('comment', 'Information attendue', "L'adhérent verra ce message.")])
                    ->action(fn (array $data, Action $action, FormulaEvaluationSlaService $sla) => $this->runServiceAction(
                        $action,
                        fn (User $user): FormulaEvaluation => $sla->pause($this->evaluation(), $user, (string) $data['comment']),
                        'Délai suspendu',
                    )),
                Action::make('refuse')
                    ->label('Refuser')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => $this->canActFrom(EvaluationStatus::UnderStudy))
                    ->modalDescription("Cette décision est définitive. L'adhérent pourra soumettre une nouvelle version.")
                    ->schema([self::textField('summary', 'Motif du refus', "L'adhérent verra ce message.")])
                    ->action(fn (array $data, Action $action, FormulaEvaluationDecisionService $decisions) => $this->runServiceAction(
                        $action,
                        fn (User $user): FormulaEvaluation => $decisions->refuse($this->evaluation(), $user, (string) $data['summary']),
                        'Formule refusée',
                    )),
            ])
                ->label('Autres actions')
                ->button()
                ->dropdownWidth(Width::ExtraSmall)
                ->color('gray'),
        ];
    }

    private static function textField(string $name, string $label, ?string $helperText = null, bool $required = true): Textarea
    {
        return Textarea::make($name)
            ->label($label)
            ->helperText($helperText)
            ->required($required)
            ->maxLength(5000)
            ->rows(4);
    }

    private function evaluation(): FormulaEvaluation
    {
        $record = $this->getRecord();

        if (! $record instanceof FormulaEvaluation) {
            abort(404);
        }

        return $record;
    }

    private function canActFrom(EvaluationStatus ...$statuses): bool
    {
        return in_array($this->evaluation()->workflow_status, $statuses, true)
            && $this->userCan('evaluate', $this->evaluation());
    }
}
