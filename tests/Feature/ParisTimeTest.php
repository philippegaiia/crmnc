<?php

use App\Enums\DerogationStatus;
use App\Enums\FormulaVersionStatus;
use App\Filament\Resources\LabIngredients\Pages\ViewLabIngredient;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\DerogationService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaEvaluationSlaService;
use App\Services\IngredientReviewDecisionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

/*
 * Times are stored in UTC. « 2027-07-14 22:30 UTC » is already 15 July, 00:30, in Paris.
 */
beforeEach(function () {
    $this->evaluator = User::factory()->evaluateur()->create();
});

it('shows times in Paris time, in winter and in summer', function (string $storedAt, string $shown) {
    $this->travelTo($storedAt);
    $adherent = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($adherent->company)->create();
    $this->actingAs($adherent);
    Filament::setCurrentPanel('portal');

    livewire(ViewLabIngredient::class, ['record' => $ingredient->getRouteKey()])->assertSee($shown);
})->with([
    'winter' => ['2027-01-05 09:30:00', '05/01/2027 10:30'],
    'summer' => ['2027-07-05 09:30:00', '05/07/2027 11:30'],
    'after midnight in Paris' => ['2027-07-14 22:30:00', '15/07/2027 00:30'],
]);

it('keeps plain dates unchanged on screen', function () {
    $this->travelTo('2027-07-14 22:30:00');
    $adherent = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($adherent->company)->create();
    Document::factory()->for($ingredient, 'documentable')->create(['valid_until' => '2028-03-09']);
    $this->actingAs($adherent);
    Filament::setCurrentPanel('portal');

    livewire(ViewLabIngredient::class, ['record' => $ingredient->getRouteKey()])->assertSee('09/03/2028');
});

it('ends and starts a derogation at midnight in Paris', function () {
    $ending = Derogation::factory()->create(['effective_from' => '2027-07-01', 'expires_at' => '2027-07-14']);
    $starting = Derogation::factory()->create(['effective_from' => '2027-07-15', 'expires_at' => '2027-07-31']);

    $this->travelTo('2027-07-14 21:59:00');
    expect($ending->status())->toBe(DerogationStatus::Active)
        ->and($starting->status())->toBe(DerogationStatus::Upcoming);

    $this->travelTo('2027-07-14 22:01:00');
    expect($ending->status())->toBe(DerogationStatus::Expired)
        ->and($starting->status())->toBe(DerogationStatus::Active);
});

it('refuses a derogation that starts before today in Paris', function () {
    $this->travelTo('2027-07-14 22:30:00');
    $ingredient = LabIngredient::factory()->create();
    $grant = fn (string $from): Derogation => app(DerogationService::class)->grant($ingredient, $this->evaluator, [
        'scope' => 'tous_usages', 'reason' => 'Motif.',
        'effective_from' => $from, 'is_permanent' => true,
    ]);

    expect(fn () => $grant('2027-07-14'))->toThrow(ValidationException::class, "avant aujourd'hui")
        ->and($grant('2027-07-15')->status())->toBe(DerogationStatus::Active);
});

it('refuses an approval that is valid until yesterday in Paris', function () {
    $this->travelTo('2027-07-14 22:30:00');
    $review = IngredientReview::factory()->create();
    $decisions = app(IngredientReviewDecisionService::class);

    expect(fn () => $decisions->approve($review, $this->evaluator, now()->setDate(2027, 7, 14)))
        ->toThrow(ValidationException::class, 'antérieure');
});

it('keeps the same Paris hour for a deadline across a clock change', function () {
    // Saturday 27 March 2027, 10:00 in Paris; clocks go forward the next night.
    $this->travelTo('2027-03-27 09:00:00');
    $evaluation = FormulaEvaluation::factory()
        ->for(FormulaVersion::factory()->state(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Soumis]), 'formulaVersion')
        ->create();
    $evaluation = app(FormulaEvaluationService::class)->markComplete($evaluation, $this->evaluator);

    $due = $evaluation->fresh()->due_at;
    $expected = now()->setTimezone('Europe/Paris')->addDays((int) $evaluation->sla_days);
    expect($due->setTimezone('Europe/Paris')->format('Y-m-d H:i'))->toBe($expected->format('Y-m-d H:i'));

    $sla = app(FormulaEvaluationSlaService::class);
    $sla->pause($evaluation->fresh(), $this->evaluator, 'Document manquant.');
    $this->travel(2)->hours();
    $sla->resume($evaluation->fresh(), $this->evaluator);

    expect($evaluation->fresh()->due_at->equalTo($due->addHours(2)))->toBeTrue();
});

it('never uses the UTC day for a business rule', function () {
    $offenders = collect(File::allFiles(app_path()))
        ->filter(fn (SplFileInfo $file): bool => $file->getFilename() !== 'ParisCalendar.php'
            && preg_match('/(?<![\w:>])today\(|(Carbon\w*|Date)::today\(|(after|before)(_or_equal)?:(today|tomorrow|yesterday)/', File::get($file->getPathname())) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getFilename())
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
