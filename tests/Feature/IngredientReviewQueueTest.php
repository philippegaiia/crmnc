<?php

use App\Enums\DocumentType;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Filament\Resources\IngredientReviews\IngredientReviewResource;
use App\Filament\Resources\IngredientReviews\Pages\ListIngredientReviews;
use App\Filament\Resources\IngredientReviews\Pages\ViewIngredientReview;
use App\Models\Document;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Supplier;
use App\Models\User;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create();
    $this->decisions = app(IngredientReviewDecisionService::class);

    $this->submitIngredient = function (array $ingredientAttributes = [], array $documentAttributes = []): IngredientReview {
        $ingredient = LabIngredient::factory()->for($this->adherent->company)->create($ingredientAttributes);
        Document::factory()
            ->for($ingredient, 'documentable')
            ->create(['type' => DocumentType::Certificate, ...$documentAttributes]);

        return app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);
    };

    $this->actAsStaff = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel('admin');
    };
});

it('shows the queue to admins, evaluators and gestionnaires', function (string $role) {
    ($this->actAsStaff)(User::factory()->{$role}()->create());

    $this->get(IngredientReviewResource::getUrl('index', panel: 'admin'))->assertSuccessful();
})->with(['admin', 'evaluateur', 'gestionnaire']);

it('keeps adherents out of the review queue', function () {
    $review = ($this->submitIngredient)();

    $this->actingAs($this->adherent)
        ->get(IngredientReviewResource::getUrl('index', panel: 'admin'))
        ->assertForbidden();

    $this->get(IngredientReviewResource::getUrl('view', ['record' => $review], panel: 'admin'))
        ->assertForbidden();

    expect(Filament::getPanel('portal')->getResources())->not->toContain(IngredientReviewResource::class);
});

it('filters the queue tabs by review status', function () {
    $submitted = ($this->submitIngredient)();
    $underReview = $this->decisions->startReview(($this->submitIngredient)(), $this->evaluator);
    $informationRequested = $this->decisions->requestInformation(($this->submitIngredient)(), $this->evaluator, 'Précisez le grade.');
    $decided = $this->decisions->approve(($this->submitIngredient)(), $this->evaluator, null);

    ($this->actAsStaff)($this->evaluator);

    livewire(ListIngredientReviews::class)
        ->assertCanSeeTableRecords([$submitted])
        ->assertCanNotSeeTableRecords([$underReview, $informationRequested, $decided])
        ->set('activeTab', 'under_review')
        ->assertCanSeeTableRecords([$underReview])
        ->assertCanNotSeeTableRecords([$submitted, $informationRequested, $decided])
        ->set('activeTab', 'information_requested')
        ->assertCanSeeTableRecords([$informationRequested])
        ->assertCanNotSeeTableRecords([$submitted, $underReview, $decided])
        ->set('activeTab', 'decided')
        ->assertCanSeeTableRecords([$decided])
        ->assertCanNotSeeTableRecords([$submitted, $underReview, $informationRequested]);
});

it('drops an answered information request from the open tabs', function () {
    $firstReview = $this->decisions->requestInformation(($this->submitIngredient)(), $this->evaluator, 'Ajoutez la fiche technique.');
    $ingredient = $firstReview->labIngredient;
    $ingredient->update(['grade' => 'Bio']);
    $resubmission = app(IngredientReviewSubmissionService::class)->submit($ingredient->refresh(), $this->adherent);

    ($this->actAsStaff)($this->evaluator);

    livewire(ListIngredientReviews::class)
        ->assertCanSeeTableRecords([$resubmission])
        ->set('activeTab', 'information_requested')
        ->assertCanNotSeeTableRecords([$firstReview, $resubmission]);
});

it('shows the frozen snapshot and only the reviewed documents', function () {
    $supplier = Supplier::factory()->create(['legal_name' => 'Fournisseur Originel']);
    $review = ($this->submitIngredient)(
        ['supplier_id' => $supplier->getKey(), 'commercial_name' => 'Huile de coco vierge'],
        ['original_name' => 'certificat-bio.pdf'],
    );
    $review = $this->decisions->requestInformation($review, $this->evaluator, 'Précisez la référence.');

    $supplier->update(['legal_name' => 'Fournisseur Renommé']);
    Document::factory()
        ->for($review->labIngredient, 'documentable')
        ->create(['type' => DocumentType::Other, 'original_name' => 'ajout-ulterieur.pdf']);

    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->assertOk()
        ->assertSee('Huile de coco vierge')
        ->assertSee('Fournisseur Originel')
        ->assertDontSee('Fournisseur Renommé')
        ->assertSee('certificat-bio.pdf')
        ->assertDontSee('ajout-ulterieur.pdf');
});

it('starts a review and approves it from the review screen', function () {
    $review = ($this->submitIngredient)();
    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction('startReview')
        ->assertNotified();

    expect($review->refresh()->status)->toBe(IngredientReviewStatus::UnderReview);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->assertActionHidden('startReview')
        ->callAction('approve', data: [
            'valid_until' => today()->addYear()->toDateString(),
            'comment' => 'Dossier conforme.',
        ])
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect($review->refresh())
        ->status->toBe(IngredientReviewStatus::Decided)
        ->decision->toBe(IngredientReviewDecision::Approved)
        ->reviewer_id->toBe($this->evaluator->getKey())
        ->and($review->valid_until->toDateString())->toBe(today()->addYear()->toDateString());
});

it('requires a comment to request information or refuse', function (string $action) {
    $review = ($this->submitIngredient)();
    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction($action, data: ['comment' => ''])
        ->assertHasFormErrors(['comment' => 'required']);

    expect($review->refresh()->status)->toBe(IngredientReviewStatus::Submitted);
})->with(['requestInformation', 'refuse']);

it('refuses a review with a reason', function () {
    $review = ($this->submitIngredient)();
    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->callAction('refuse', data: ['comment' => 'Certificat illisible.'])
        ->assertHasNoFormErrors();

    expect($review->refresh())
        ->decision->toBe(IngredientReviewDecision::Refused)
        ->comment->toBe('Certificat illisible.');
});

it('shows decision actions only to deciders and only on open reviews', function () {
    $open = ($this->submitIngredient)();
    $decided = $this->decisions->approve(($this->submitIngredient)(), $this->evaluator, null);

    ($this->actAsStaff)(User::factory()->gestionnaire()->create());

    livewire(ViewIngredientReview::class, ['record' => $open->getRouteKey()])
        ->assertOk()
        ->assertActionHidden('startReview')
        ->assertActionHidden('requestInformation')
        ->assertActionHidden('approve')
        ->assertActionHidden('refuse');

    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $open->getRouteKey()])
        ->assertActionVisible('startReview')
        ->assertActionVisible('requestInformation')
        ->assertActionVisible('approve')
        ->assertActionVisible('refuse');

    livewire(ViewIngredientReview::class, ['record' => $decided->getRouteKey()])
        ->assertActionHidden('startReview')
        ->assertActionHidden('requestInformation')
        ->assertActionHidden('approve')
        ->assertActionHidden('refuse');
});

it('defaults the approval validity to the earliest reviewed document expiry', function () {
    $ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
    Document::factory()->for($ingredient, 'documentable')->create([
        'type' => DocumentType::Certificate,
        'valid_until' => today()->addMonths(8),
    ]);
    Document::factory()->for($ingredient, 'documentable')->create([
        'type' => DocumentType::TechnicalSheet,
        'valid_until' => today()->addMonths(3),
    ]);
    $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $this->adherent);

    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->mountAction('approve')
        ->assertSchemaStateSet(['valid_until' => today()->addMonths(3)->toDateString()]);
});

it('shows a service rejection as a notification instead of failing', function () {
    $review = ($this->submitIngredient)();
    ($this->actAsStaff)($this->evaluator);

    $page = livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()]);

    $review->labIngredient->forceFill(['grade' => 'Changé en douce'])->saveQuietly();

    $page->callAction('approve', data: ['valid_until' => null])
        ->assertNotified("L'ingrédient a changé depuis la soumission ; une nouvelle soumission est nécessaire.")
        ->assertActionNotMounted('approve');

    expect($review->refresh()->status)->toBe(IngredientReviewStatus::Submitted);
});

it('does not propose an already expired document date as approval validity', function () {
    $review = ($this->submitIngredient)([], ['valid_until' => today()->subMonth()]);
    ($this->actAsStaff)($this->evaluator);

    livewire(ViewIngredientReview::class, ['record' => $review->getRouteKey()])
        ->mountAction('approve')
        ->assertSchemaStateSet(['valid_until' => null]);
});
