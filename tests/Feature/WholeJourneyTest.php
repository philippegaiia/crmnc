<?php

use App\Enums\DocumentType;
use App\Enums\OrganicCertificationStatus;
use App\Filament\Widgets\EvaluatorAttention;
use App\Filament\Widgets\ManagerAttention;
use App\Models\Company;
use App\Models\Formula;
use App\Models\IngredientRef;
use App\Models\Membership;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\FollowUpService;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaVersionCreationService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\LabIngredientCreationService;
use App\Services\MemberDashboardService;
use App\Services\MembershipActivationService;
use App\Services\MembershipService;
use App\Services\ParisCalendar;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

it('follows a member from joining to the attestation, on every home page', function () {
    config([
        'membership.association_address' => '1 rue de la Paix, Paris',
        'membership.signatory_name' => 'Signataire',
        'membership.signatory_role' => 'Présidence',
    ]);
    $manager = User::factory()->gestionnaire()->create();
    $evaluator = User::factory()->evaluateur()->create();
    $company = Company::factory()->create(['legal_name' => 'Savonnerie du Lac']);
    $member = User::factory()->adherent($company)->create();

    $home = function () use ($company, $member): array {
        actingAs($member);
        get('/portal')->assertOk()->assertSee('Savon au lait');
        $data = app(MemberDashboardService::class)->for($company);

        return ['todo' => array_column($data['todo'], 'label'), 'products' => array_column($data['products'], 'status'), 'attestation' => $data['attestation']?->number];
    };
    $staffSees = function (User $user, string $widget, array $texts): void {
        actingAs($user);
        Filament::setCurrentPanel('admin');
        livewire($widget)->assertSeeInOrder($texts);
    };
    $lastMessage = fn (User $user): ?string => $user->notifications()->latest('created_at')->first()?->data['title'];

    // The association registers the membership, then activates it.
    $membership = app(MembershipService::class)->create($company, $manager, ['starts_on' => ParisCalendar::today()->toDateString(), 'amount_due' => 0]);
    app(MembershipActivationService::class)->activate($membership, $manager);
    expect($company->fresh()->commercial_status->value)->toBe('converti')->and($lastMessage($member))->toBe('Adhésion activée');

    // The member describes an ingredient, a formula and a product.
    $this->travel(1)->hours();
    Storage::disk('local')->put('documents/fiche.pdf', '%PDF-1.4 fiche');
    $ingredient = app(LabIngredientCreationService::class)->createAndSubmit([
        'company_id' => $company->id,
        'ingredient_ref_id' => IngredientRef::factory()->create()->id,
        'supplier_id' => Supplier::factory()->create()->id,
        'commercial_name' => 'Huile de coco du lac',
        'organic_certification_status' => OrganicCertificationStatus::Certified,
        'organic_content_percentage' => 100,
    ], [['type' => DocumentType::TechnicalSheet, 'file_path' => 'documents/fiche.pdf', 'received_date' => ParisCalendar::today()]], $member);
    $formula = Formula::factory()->for($company)->create(['internal_code' => 'SAVON-LAIT', 'is_active' => true]);
    $version = app(FormulaVersionCreationService::class)->createDraft($formula, $member);
    $version->lines()->create(['ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->id, 'percentage' => 100, 'position' => 1]);
    Product::factory()->for($company)->create(['name' => 'Savon au lait', 'current_formula_version_id' => $version->id]);

    expect($home())->toBe(['todo' => [], 'products' => ['Brouillon'], 'attestation' => null])
        ->and($lastMessage($evaluator))->toBe('Nouvel ingrédient à revoir');
    $staffSees($evaluator, EvaluatorAttention::class, ['Ingrédients à revoir', '1', 'Dossiers à contrôler', '0']);

    // The committee asks for something, the member answers, the committee approves.
    $this->travel(1)->hours();
    $reviews = app(IngredientReviewDecisionService::class);
    $reviews->requestInformation($ingredient->latestReview()->firstOrFail(), $evaluator, 'Précisez le grade.');
    expect($home()['todo'])->toBe(['Compléter : Huile de coco du lac (informations demandées)'])
        ->and($lastMessage($member))->toBe('Informations demandées');

    $this->travel(1)->hours();
    $ingredient->refresh()->update(['grade' => 'Vierge']);
    app(IngredientReviewSubmissionService::class)->submit($ingredient, $member);
    expect($home()['todo'])->toBe([])->and($lastMessage($evaluator))->toBe('Ingrédient soumis de nouveau');

    $this->travel(1)->hours();
    $reviews->approve($ingredient->latestReview()->firstOrFail(), $evaluator, null);
    expect($home())->toMatchArray(['todo' => ['Soumettre : SAVON-LAIT, version 1 (prête)'], 'products' => ['Formule prête à soumettre']]);

    // The member submits the formula; the committee studies it and accepts it.
    $this->travel(1)->hours();
    app(FormulaVersionSubmissionService::class)->submit($version, $member);
    expect($home())->toMatchArray(['todo' => [], 'products' => ['Soumis, dossier en cours de contrôle']])
        ->and($lastMessage($evaluator))->toBe('Nouvelle formule à contrôler');
    $staffSees($evaluator, EvaluatorAttention::class, ['Dossiers à contrôler', '1', 'Dossiers en étude', '0']);

    $evaluation = $version->evaluation()->firstOrFail();
    app(FormulaEvaluationService::class)->markComplete($evaluation, $evaluator);
    expect($home()['products'][0])->toStartWith('En étude, réponse prévue avant le');
    $staffSees($evaluator, EvaluatorAttention::class, ['Dossiers à contrôler', '0', 'Dossiers en étude', '1']);

    $this->travel(1)->hours();
    $evaluation->checks()->update(['result' => 'conforme']);
    app(FormulaEvaluationDecisionService::class)->accept($evaluation, $evaluator);
    expect($home()['products'])->toBe(["Accepté, pas encore sur l'attestation"])->and($lastMessage($member))->toBe('Formule acceptée');
    $staffSees($manager, ManagerAttention::class, ['Attestations à préparer', '1']);

    // The association issues the attestation, and the member can download it.
    $this->travel(1)->hours();
    $attestation = app(AttestationIssuanceService::class)->issue($membership->refresh(), $manager, $company->products()->pluck('id')->all());
    expect($home())->toBe(['todo' => [], 'products' => ["Accepté, sur l'attestation"], 'attestation' => $attestation->number])
        ->and($lastMessage($member))->toBe('Attestation disponible')
        ->and(app(FollowUpService::class)->attestationsToPrepare(Membership::query())->count())->toBe(0);
    get(route('attestations.download', $attestation))->assertOk()->assertHeader('content-type', 'application/pdf');
});
