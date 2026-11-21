<?php

use App\Enums\DocumentType;
use App\Filament\Resources\LabIngredients\Pages\ViewLabIngredient;
use App\Models\Document;
use App\Models\LabIngredient;
use App\Models\User;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->evaluator = User::factory()->evaluateur()->create(['name' => 'Camille Comité']);
    $this->ingredient = LabIngredient::factory()->for($this->adherent->company)->create();
    Document::factory()
        ->for($this->ingredient, 'documentable')
        ->create(['type' => DocumentType::Certificate]);

    $review = app(IngredientReviewSubmissionService::class)->submit($this->ingredient, $this->adherent);
    app(IngredientReviewDecisionService::class)->requestInformation(
        $review,
        $this->evaluator,
        'Merci de joindre la fiche technique du lot 2026.',
    );
});

it('shows the review history and comments to the member without the evaluator name', function () {
    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(ViewLabIngredient::class, ['record' => $this->ingredient->getRouteKey()])
        ->assertSee('Historique des revues')
        ->assertSeeInOrder(['Historique des revues', 'Informations demandées', 'Commentaire du comité', 'Merci de joindre la fiche technique du lot 2026.'])
        ->assertDontSee('Camille Comité');
});

it('shows the evaluator name in the admin panel', function () {
    $this->actingAs(User::factory()->admin()->create());
    Filament::setCurrentPanel('admin');

    livewire(ViewLabIngredient::class, ['record' => $this->ingredient->getRouteKey()])
        ->assertSee('Historique des revues')
        ->assertSee('Camille Comité');
});
