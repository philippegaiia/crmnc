<?php

use App\Enums\DocumentType;
use App\Enums\IngredientReviewStatus;
use App\Filament\Resources\FormulaEvaluations\Pages\ViewFormulaEvaluation;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Filament\Resources\IngredientReviews\Pages\ViewIngredientReview;
use App\Filament\Resources\LabIngredients\Pages\EditLabIngredient;
use App\Filament\Resources\LabIngredients\Pages\ViewLabIngredient;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Livewire\Features\SupportTesting\Testable;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();

    $this->ingredient = function (bool $withDocument = true): LabIngredient {
        $ingredient = LabIngredient::factory()->for($this->adherent->company)->create(['commercial_name' => 'Karité brut']);

        if ($withDocument) {
            Document::factory()->for($ingredient, 'documentable')->create(['type' => DocumentType::Certificate]);
        }

        return $ingredient;
    };

    $this->readyVersion = function (float $percentage = 100): FormulaVersion {
        $ingredient = ($this->ingredient)();
        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
        app(IngredientReviewDecisionService::class)->approve($review, $this->evaluator, null);

        return FormulaLine::factory()
            ->for(FormulaVersion::factory()->for(Formula::factory()->for($this->adherent->company)->state(['internal_code' => 'CREME-9'])), 'version')
            ->create(['ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->getKey(), 'percentage' => $percentage, 'position' => 1])
            ->version;
    };

    $this->actAs = function (User $user, string $panel): void {
        $this->actingAs($user);
        Filament::setCurrentPanel($panel);
    };

    /** Visible buttons directly in the page header; a menu counts as one. */
    $this->headerButtonCount = fn (Testable $page): int => collect($page->instance()->getCachedHeaderActions())
        ->filter(fn (Action|ActionGroup $action): bool => $action->isVisible())
        ->count();
});

it('tells the member why an ingredient cannot be submitted', function () {
    $ingredient = ($this->ingredient)(withDocument: false);
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->callAction('submitForReview')
        ->assertNotified('Ajoutez au moins une fiche technique ou un certificat avant la soumission.')
        ->assertActionNotMounted('submitForReview');

    expect($ingredient->reviews()->exists())->toBeFalse();
});

it('saves pending ingredient edits before submitting them', function () {
    $ingredient = ($this->ingredient)();
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->fillForm(['commercial_name' => 'Karité raffiné'])
        ->callAction('submitForReview')
        ->assertNotified('Ingrédient soumis pour revue');

    $review = $ingredient->reviews()->sole();

    expect($review->status)->toBe(IngredientReviewStatus::Submitted)
        ->and($review->submission_snapshot['commercial_name'])->toBe('Karité raffiné');
});

it('closes the dialog and shows the invalid fields when an ingredient form is invalid', function () {
    $ingredient = ($this->ingredient)();
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->fillForm(['commercial_name' => null])
        ->callAction('submitForReview')
        ->assertNotified('Corrigez les champs signalés avant de soumettre.')
        ->assertActionNotMounted('submitForReview')
        ->assertHasErrors('data.commercial_name');

    expect($ingredient->reviews()->exists())->toBeFalse();
});

it('closes the dialog and shows the invalid fields when a formula form is invalid', function () {
    $version = ($this->readyVersion)();
    ($this->actAs)($this->adherent, 'portal');

    $page = livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()]);
    $line = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$line}.percentage", 150)
        ->callAction('submit')
        ->assertNotified('Corrigez les champs signalés avant de soumettre.')
        ->assertActionNotMounted('submit')
        ->assertHasErrors("data.lines.{$line}.percentage");

    expect($version->refresh()->isSubmitted())->toBeFalse();
});

it('colours the formula total with the tolerance from the settings', function (float $tolerance, string $color) {
    config(['evaluation.total_tolerance' => $tolerance]);
    expect(app(SettingsService::class)->totalTolerance())->toBe($tolerance);

    $version = ($this->readyVersion)(99.96);
    ($this->actAs)($this->adherent, 'portal');

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->assertSchemaComponentExists(
            'formula_total',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->getColor($entry->getState()) === $color,
        );
})->with([
    'within the tolerance' => [0.05, 'success'],
    'outside the tolerance' => [0.01, 'warning'],
]);

it('keeps the review buttons within the page header and names the ingredient', function () {
    $review = app(IngredientReviewSubmissionService::class)->submit(($this->ingredient)(), $this->adherent);
    ($this->actAs)($this->evaluator, 'admin');

    $page = livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()]);

    expect($page->instance()->getTitle())->toBe('Karité brut')
        ->and(($this->headerButtonCount)($page))->toBeLessThanOrEqual(3);

    foreach (['startReview', 'requestInformation', 'approve', 'refuse', 'grantDerogation'] as $action) {
        $page->assertActionVisible($action);
    }
});

it('keeps the evaluation buttons within the page header and names the formula', function () {
    $evaluation = app(FormulaVersionSubmissionService::class)->submit(($this->readyVersion)(), $this->adherent)->evaluation;
    expect($evaluation)->toBeInstanceOf(FormulaEvaluation::class);
    app(FormulaEvaluationService::class)->markComplete($evaluation, $this->evaluator);
    ($this->actAs)($this->evaluator, 'admin');

    $page = livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()]);

    expect($page->instance()->getTitle())->toBe('CREME-9 · v1')
        ->and(($this->headerButtonCount)($page))->toBeLessThanOrEqual(3);

    foreach (['answerChecks', 'pause', 'accept', 'refuse'] as $action) {
        $page->assertActionVisible($action);
    }
});

it('has a French text for every Filament string the panels can show', function () {
    $unusedFeatures = ['query-builder', 'auth/multi-factor', 'auth/http', 'auth/pages/edit-profile', 'rich_editor', 'tenant_menu'];
    $missing = [];

    foreach (glob(base_path('vendor/filament/*/resources/lang/en')) ?: [] as $directory) {
        $package = basename(dirname($directory, 3));
        $namespace = match ($package) {
            'filament' => 'filament-panels',
            'support' => 'filament',
            default => "filament-{$package}",
        };
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $group = substr($file->getPathname(), strlen($directory) + 1, -4);

            foreach (array_keys(Arr::dot(require $file->getPathname())) as $key) {
                $fullKey = "{$namespace}::{$group}.{$key}";

                if (! str($fullKey)->contains($unusedFeatures) && ! Lang::hasForLocale($fullKey, 'fr')) {
                    $missing[] = $fullKey;
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('shows the saved checklist answers without reloading the page', function () {
    $evaluation = app(FormulaVersionSubmissionService::class)->submit(($this->readyVersion)(), $this->adherent)->evaluation;
    app(FormulaEvaluationService::class)->markComplete($evaluation, $this->evaluator);
    ($this->actAs)($this->evaluator, 'admin');

    $check = $evaluation->checks()->firstOrFail();

    livewire(ViewFormulaEvaluation::class, ['record' => $evaluation->getRouteKey()])
        ->assertDontSee('Réponse du comité')
        ->mountAction('answerChecks')
        // Like the browser: the field changes and the click arrive in one request.
        ->update(
            calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            updates: [
                "mountedActions.0.data.check_{$check->getKey()}.result" => 'conforme',
                "mountedActions.0.data.check_{$check->getKey()}.comment" => 'Réponse du comité',
            ],
        )
        ->assertNotified('Grille enregistrée')
        ->assertSee('Réponse du comité');
});

it('writes dates the French way', function () {
    $this->travelTo('2027-01-05 09:30:00');
    $ingredient = ($this->ingredient)();
    ($this->actAs)($this->adherent, 'portal');

    livewire(ViewLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->assertSee('05/01/2027 09:30')
        ->assertDontSee('janv.');
});
