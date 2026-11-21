<?php

use App\Enums\DocumentControlStatus;
use App\Enums\DocumentType;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Product;
use App\Models\User;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\ProductReadinessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->decisions = app(IngredientReviewDecisionService::class);

    $this->submitIngredient = function (?LabIngredient $ingredient = null): IngredientReview {
        $ingredient ??= LabIngredient::factory()->for($this->adherent->company)->create();

        if (! $ingredient->documents()->exists()) {
            Document::factory()
                ->for($ingredient, 'documentable')
                ->create(['type' => DocumentType::Certificate]);
        }

        return app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
    };

    $this->readinessFor = function (Product $product): bool {
        $freshProduct = Product::query()->findOrFail($product->getKey());

        return collect(app(ProductReadinessService::class)->assess($freshProduct)['checks'])
            ->keyBy('key')['ingredient_approvals']['passed'];
    };
});

it('starts a submitted review and records the reviewer', function () {
    $review = ($this->submitIngredient)();

    $started = $this->decisions->startReview($review, $this->evaluator);

    expect($started->status)->toBe(IngredientReviewStatus::UnderReview)
        ->and($started->reviewer_id)->toBe($this->evaluator->getKey())
        ->and($started->decision)->toBeNull();
});

it('decides a review from submitted or under review', function (bool $startFirst, string $action) {
    $review = ($this->submitIngredient)();

    if ($startFirst) {
        $review = $this->decisions->startReview($review, $this->evaluator);
    }

    $decided = match ($action) {
        'approve' => $this->decisions->approve($review, $this->evaluator, today()->addYear(), 'Dossier complet.'),
        'refuse' => $this->decisions->refuse($review, $this->evaluator, 'Certificat non conforme.'),
        'request' => $this->decisions->requestInformation($review, $this->evaluator, 'Merci de fournir la fiche technique.'),
    };

    expect($decided->reviewer_id)->toBe($this->evaluator->getKey());

    match ($action) {
        'approve' => expect($decided->status)->toBe(IngredientReviewStatus::Decided)
            ->and($decided->decision)->toBe(IngredientReviewDecision::Approved)
            ->and($decided->decided_at)->not->toBeNull()
            ->and($decided->valid_until->toDateString())->toBe(today()->addYear()->toDateString())
            ->and($decided->comment)->toBe('Dossier complet.'),
        'refuse' => expect($decided->status)->toBe(IngredientReviewStatus::Decided)
            ->and($decided->decision)->toBe(IngredientReviewDecision::Refused)
            ->and($decided->decided_at)->not->toBeNull()
            ->and($decided->comment)->toBe('Certificat non conforme.'),
        'request' => expect($decided->status)->toBe(IngredientReviewStatus::InformationRequested)
            ->and($decided->decision)->toBeNull()
            ->and($decided->decided_at)->toBeNull()
            ->and($decided->comment)->toBe('Merci de fournir la fiche technique.'),
    };
})->with([
    'from submitted' => false,
    'from under review' => true,
])->with(['approve', 'refuse', 'request']);

it('rejects transitions from statuses that do not allow them', function () {
    $review = ($this->submitIngredient)();
    $underReview = $this->decisions->startReview($review, $this->evaluator);

    expect(fn () => $this->decisions->startReview($underReview, $this->evaluator))
        ->toThrow(ValidationException::class);

    $informationRequested = $this->decisions->requestInformation($underReview, $this->evaluator, 'Précisez le grade.');

    expect(fn () => $this->decisions->startReview($informationRequested, $this->evaluator))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->approve($informationRequested, $this->evaluator, null))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->refuse($informationRequested, $this->evaluator, 'Non.'))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->requestInformation($informationRequested, $this->evaluator, 'Encore.'))->toThrow(ValidationException::class);

    $decided = $this->decisions->approve(($this->submitIngredient)(), $this->evaluator, null);

    expect(fn () => $this->decisions->startReview($decided, $this->evaluator))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->refuse($decided, $this->evaluator, 'Trop tard.'))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->approve($decided, $this->evaluator, null))->toThrow(ValidationException::class);
});

it('requires a comment to request information or refuse', function (string $comment) {
    $review = ($this->submitIngredient)();

    expect(fn () => $this->decisions->requestInformation($review, $this->evaluator, $comment))->toThrow(ValidationException::class)
        ->and(fn () => $this->decisions->refuse($review, $this->evaluator, $comment))->toThrow(ValidationException::class)
        ->and($review->refresh()->status)->toBe(IngredientReviewStatus::Submitted);
})->with([
    'empty' => '',
    'whitespace' => "   \n ",
    'too long' => str_repeat('a', 5001),
]);

it('rejects an approval validity date in the past and accepts today', function () {
    $review = ($this->submitIngredient)();

    expect(fn () => $this->decisions->approve($review, $this->evaluator, today()->subDay()))
        ->toThrow(ValidationException::class);

    $approved = $this->decisions->approve($review, $this->evaluator, today());

    expect($approved->valid_until->toDateString())->toBe(today()->toDateString());
});

it('only lets active admins and evaluators decide', function (string $actorKind) {
    $review = ($this->submitIngredient)();
    $actor = match ($actorKind) {
        'gestionnaire' => User::factory()->gestionnaire()->create(),
        'adherent' => $this->adherent,
        'inactive evaluator' => User::factory()->evaluateur()->create(['is_active' => false]),
    };

    expect(fn () => $this->decisions->startReview($review, $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->decisions->approve($review, $actor, null))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->decisions->refuse($review, $actor, 'Non.'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->decisions->requestInformation($review, $actor, 'Précisez.'))->toThrow(AuthorizationException::class)
        ->and($review->refresh()->status)->toBe(IngredientReviewStatus::Submitted);
})->with(['gestionnaire', 'adherent', 'inactive evaluator']);

it('lets an admin decide', function () {
    $approved = $this->decisions->approve(($this->submitIngredient)(), User::factory()->admin()->create(), null);

    expect($approved->decision)->toBe(IngredientReviewDecision::Approved);
});

it('lets another evaluator decide a review someone else started', function () {
    $review = $this->decisions->startReview(($this->submitIngredient)(), $this->evaluator);
    $otherEvaluator = User::factory()->evaluateur()->create();

    $approved = $this->decisions->approve($review, $otherEvaluator, null);

    expect($approved->reviewer_id)->toBe($otherEvaluator->getKey());
});

it('only decides the latest submission of an ingredient', function () {
    $firstReview = ($this->submitIngredient)();
    $this->decisions->requestInformation($firstReview, $this->evaluator, 'Ajoutez le certificat bio.');
    $ingredient = $firstReview->labIngredient;
    $ingredient->update(['grade' => 'Bio']);
    $secondReview = ($this->submitIngredient)($ingredient->refresh());

    $staleFirst = IngredientReview::query()->findOrFail($firstReview->getKey());
    $staleFirst->setRawAttributes([...$staleFirst->getAttributes(), 'status' => IngredientReviewStatus::Submitted->value]);

    expect(fn () => $this->decisions->approve($staleFirst, $this->evaluator, null))
        ->toThrow(ValidationException::class, 'Seule la dernière soumission peut être décidée.')
        ->and($secondReview->refresh()->status)->toBe(IngredientReviewStatus::Submitted);
});

it('refuses to approve when the ingredient changed since submission', function () {
    $review = ($this->submitIngredient)();
    $ingredient = $review->labIngredient;
    $ingredient->forceFill(['grade' => 'Changé en douce'])->saveQuietly();

    expect(fn () => $this->decisions->approve($review, $this->evaluator, null))
        ->toThrow(ValidationException::class, "L'ingrédient a changé depuis la soumission");
});

it('sets the reviewed documents control status on decision', function () {
    $approvedReview = ($this->submitIngredient)();
    $approvedDocument = Document::query()->whereIn('id', $approvedReview->submitted_document_ids)->sole();
    $this->decisions->approve($approvedReview, $this->evaluator, null);

    $refusedReview = ($this->submitIngredient)();
    $refusedDocument = Document::query()->whereIn('id', $refusedReview->submitted_document_ids)->sole();
    $this->decisions->refuse($refusedReview, $this->evaluator, 'Certificat expiré.');

    $requestedReview = ($this->submitIngredient)();
    $requestedDocument = Document::query()->whereIn('id', $requestedReview->submitted_document_ids)->sole();
    $this->decisions->requestInformation($requestedReview, $this->evaluator, 'Précisez la référence.');

    expect($approvedDocument->refresh()->control_status)->toBe(DocumentControlStatus::Validated)
        ->and($approvedDocument->verified_by)->toBe($this->evaluator->getKey())
        ->and($approvedDocument->verified_at)->not->toBeNull()
        ->and($refusedDocument->refresh()->control_status)->toBe(DocumentControlStatus::Refused)
        ->and($refusedDocument->verified_by)->toBe($this->evaluator->getKey())
        ->and($requestedDocument->refresh()->control_status)->toBe(DocumentControlStatus::ToVerify)
        ->and($requestedDocument->verified_by)->toBeNull();
});

it('does not touch documents outside the reviewed snapshot', function () {
    $review = ($this->submitIngredient)();
    $this->decisions->startReview($review, $this->evaluator);
    $this->decisions->requestInformation($review->refresh(), $this->evaluator, 'Ajoutez un document.');

    $laterDocument = Document::factory()
        ->for($review->labIngredient, 'documentable')
        ->create(['type' => DocumentType::Other]);
    $secondReview = ($this->submitIngredient)($review->labIngredient->refresh());
    $outsider = Document::factory()
        ->for(LabIngredient::factory()->for($this->adherent->company), 'documentable')
        ->create(['type' => DocumentType::Certificate]);

    $this->decisions->approve($secondReview, $this->evaluator, null);

    expect($laterDocument->refresh()->control_status)->toBe(DocumentControlStatus::Validated)
        ->and($outsider->refresh()->control_status)->toBe(DocumentControlStatus::Received);
});

it('tells the second evaluator when a review was already handled', function () {
    $review = ($this->submitIngredient)();
    $staleCopy = IngredientReview::query()->findOrFail($review->getKey());

    $this->decisions->approve($review, $this->evaluator, null);

    expect(fn () => $this->decisions->refuse($staleCopy, User::factory()->evaluateur()->create(), 'Non conforme.'))
        ->toThrow(ValidationException::class)
        ->and($review->refresh()->decision)->toBe(IngredientReviewDecision::Approved);
});

it('keeps closed reviews immutable and never deletes reviews', function () {
    $decided = $this->decisions->approve(($this->submitIngredient)(), $this->evaluator, null);
    $requested = $this->decisions->requestInformation(($this->submitIngredient)(), $this->evaluator, 'Précisez.');
    $open = ($this->submitIngredient)();

    expect(fn () => $decided->update(['comment' => 'Réécrit']))->toThrow(ValidationException::class)
        ->and(fn () => $requested->update(['comment' => 'Réécrit']))->toThrow(ValidationException::class)
        ->and(fn () => $decided->delete())->toThrow(ValidationException::class)
        ->and(fn () => $open->delete())->toThrow(ValidationException::class);

    $open->update(['status' => IngredientReviewStatus::UnderReview]);

    expect($open->refresh()->status)->toBe(IngredientReviewStatus::UnderReview)
        ->and($decided->refresh()->comment)->toBeNull()
        ->and(IngredientReview::query()->count())->toBe(3);
});

it('makes an approval immediately reusable for readiness without another review', function () {
    $ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
    $review = ($this->submitIngredient)($ingredient);

    $makeProduct = function () use ($ingredient): Product {
        $formula = Formula::factory()->for($this->adherent->company)->create();
        $version = FormulaVersion::factory()->for($formula)->create();
        FormulaLine::factory()
            ->for($version, 'version')
            ->create([
                'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                'lab_ingredient_id' => $ingredient->getKey(),
                'percentage' => 100,
            ]);

        return Product::factory()->for($this->adherent->company)->create([
            'current_formula_version_id' => $version->getKey(),
        ]);
    };

    $firstProduct = $makeProduct();

    expect(($this->readinessFor)($firstProduct))->toBeFalse();

    $this->decisions->approve($review, $this->evaluator, today()->addYear());

    $secondProduct = $makeProduct();

    expect(($this->readinessFor)($firstProduct))->toBeTrue()
        ->and(($this->readinessFor)($secondProduct))->toBeTrue()
        ->and(IngredientReview::query()->where('lab_ingredient_id', $ingredient->getKey())->count())->toBe(1);
});
