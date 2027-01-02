<?php

use App\Enums\DocumentType;
use App\Enums\IngredientReviewDecision;
use App\Enums\IngredientReviewStatus;
use App\Enums\LabIngredientStatus;
use App\Filament\Resources\LabIngredients\Pages\ListLabIngredients;
use App\Filament\Resources\LabIngredients\Pages\ViewLabIngredient;
use App\Models\Document;
use App\Models\IngredientRef;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Supplier;
use App\Models\User;
use App\Services\IngredientReviewSubmissionService;
use App\Services\LabIngredientStatusService;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->approveIngredient = function (LabIngredient $ingredient, User $user, array $attributes = []): IngredientReview {
        Document::factory()
            ->for($ingredient, 'documentable')
            ->create(['type' => DocumentType::Certificate]);

        $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $user);

        $review->update([
            'status' => IngredientReviewStatus::Decided,
            'decision' => IngredientReviewDecision::Approved,
            'decided_at' => now(),
            ...$attributes,
        ]);

        return $review->refresh();
    };
});

it('reports brouillon, submitted, under review, information requested and refused states', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();
    $statusService = app(LabIngredientStatusService::class);

    expect($statusService->status($ingredient))->toBe(LabIngredientStatus::NotSubmitted);

    Document::factory()
        ->for($ingredient, 'documentable')
        ->create(['type' => DocumentType::Certificate]);

    $review = app(IngredientReviewSubmissionService::class)->submit($ingredient, $user);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::Submitted);

    $review->update(['status' => IngredientReviewStatus::UnderReview]);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::UnderReview);

    $review->update(['status' => IngredientReviewStatus::InformationRequested]);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::InformationRequested);

    $refusedIngredient = LabIngredient::factory()->for($user->company)->create();
    Document::factory()
        ->for($refusedIngredient, 'documentable')
        ->create(['type' => DocumentType::Certificate]);
    $refusedReview = app(IngredientReviewSubmissionService::class)->submit($refusedIngredient, $user);
    $refusedReview->update([
        'status' => IngredientReviewStatus::Decided,
        'decision' => IngredientReviewDecision::Refused,
        'decided_at' => now(),
    ]);

    expect($statusService->status($refusedIngredient->refresh()))->toBe(LabIngredientStatus::Refused);
});

it('keeps an unchanged approval valid', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();

    ($this->approveIngredient)($ingredient, $user);

    $statusService = app(LabIngredientStatusService::class);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::Approved)
        ->and($statusService->hasValidApproval($ingredient))->toBeTrue()
        ->and($statusService->hasChangedSinceApproval($ingredient))->toBeFalse();
});

it('reports brouillon when an essential field changes after approval', function (string $field, mixed $value) {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();

    ($this->approveIngredient)($ingredient, $user);

    $ingredient->update([$field => value($value)]);

    $statusService = app(LabIngredientStatusService::class);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::NotSubmitted)
        ->and($statusService->hasChangedSinceApproval($ingredient))->toBeTrue()
        ->and($statusService->hasValidApproval($ingredient))->toBeFalse();
})->with([
    'commercial name' => ['commercial_name', 'Nouveau nom commercial'],
    'supplier reference' => ['supplier_reference', 'NOUVELLE-REF'],
    'grade' => ['grade', 'Nouveau grade'],
    'supplier' => ['supplier_id', fn (): int => Supplier::factory()->create()->getKey()],
    'organic content' => ['organic_content_percentage', 42.5],
]);

it('reports brouillon when a document is added after approval', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();

    ($this->approveIngredient)($ingredient, $user);

    Document::factory()
        ->for($ingredient, 'documentable')
        ->create(['type' => DocumentType::Other]);

    $statusService = app(LabIngredientStatusService::class);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::NotSubmitted)
        ->and($statusService->hasChangedSinceApproval($ingredient))->toBeTrue();
});

it('keeps the approval valid when only reference labels are renamed', function () {
    $user = User::factory()->adherent()->create();
    $ingredientRef = IngredientRef::factory()->create();
    $supplier = Supplier::factory()->create();
    $ingredient = LabIngredient::factory()
        ->for($user->company)
        ->for($ingredientRef, 'ingredientRef')
        ->for($supplier, 'supplier')
        ->create();

    ($this->approveIngredient)($ingredient, $user);

    $supplier->update(['legal_name' => 'Fournisseur renommé']);
    $ingredientRef->update(['display_name' => 'Référence renommée']);

    expect(app(LabIngredientStatusService::class)->status($ingredient->refresh()))
        ->toBe(LabIngredientStatus::Approved);
});

it('expires an approval after its validity date', function () {
    $user = User::factory()->adherent()->create();
    $statusService = app(LabIngredientStatusService::class);

    $validToday = LabIngredient::factory()->for($user->company)->create();
    ($this->approveIngredient)($validToday, $user, ['valid_until' => today()]);

    $expired = LabIngredient::factory()->for($user->company)->create();
    ($this->approveIngredient)($expired, $user, ['valid_until' => today()->subDay()]);

    expect($statusService->status($validToday->refresh()))->toBe(LabIngredientStatus::Approved)
        ->and($statusService->status($expired->refresh()))->toBe(LabIngredientStatus::Expired);
});

it('reports a changed and expired approval as brouillon', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();
    ($this->approveIngredient)($ingredient, $user, ['valid_until' => today()->subDay()]);

    $ingredient->update(['grade' => 'Nouveau grade']);

    expect(app(LabIngredientStatusService::class)->status($ingredient->refresh()))
        ->toBe(LabIngredientStatus::NotSubmitted);
});

it('uses the exact BUILD_SPEC backed values and labels', function () {
    expect(collect(LabIngredientStatus::cases())->mapWithKeys(
        fn (LabIngredientStatus $status): array => [$status->value => $status->getLabel()],
    )->all())->toBe([
        'brouillon' => 'Brouillon',
        'soumis' => 'Soumis',
        'en_revue' => 'En revue',
        'info_demandee' => 'Informations demandées',
        'approuve' => 'Approuvé',
        'refuse' => 'Refusé',
        'expire' => 'Expiré',
    ]);
});

it('allows resubmission after a change and reports submitted', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();

    ($this->approveIngredient)($ingredient, $user);

    $ingredient->update(['grade' => 'Nouveau grade']);

    $statusService = app(LabIngredientStatusService::class);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::NotSubmitted);

    app(IngredientReviewSubmissionService::class)->submit($ingredient, $user);

    expect($statusService->status($ingredient->refresh()))->toBe(LabIngredientStatus::Submitted)
        ->and($statusService->hasChangedSinceApproval($ingredient))->toBeFalse();
});

it('explains a brouillon status caused by a change after approval', function () {
    $user = User::factory()->adherent()->create();
    $ingredient = LabIngredient::factory()->for($user->company)->create();
    ($this->approveIngredient)($ingredient, $user);
    $ingredient->update(['grade' => 'Nouveau grade']);

    $this->actingAs($user);
    Filament::setCurrentPanel('portal');

    livewire(ViewLabIngredient::class, ['record' => $ingredient->getRouteKey()])
        ->assertSee("Modifié depuis l'approbation : à soumettre de nouveau");

    livewire(ListLabIngredients::class)
        ->assertSee("Modifié depuis l'approbation : à soumettre de nouveau");
});
