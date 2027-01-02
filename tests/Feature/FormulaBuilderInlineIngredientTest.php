<?php

use App\Enums\DocumentType;
use App\Enums\IngredientReviewStatus;
use App\Enums\OrganicCertificationStatus;
use App\Filament\Resources\FormulaVersions\Pages\EditFormulaVersion;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\IngredientRef;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LabIngredientCreationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->adherent = User::factory()->adherent()->create();
    $this->ingredientRef = IngredientRef::factory()->create();
    $this->supplier = Supplier::factory()->create(['is_active' => true]);

    $this->storedPdf = function (string $name): string {
        $path = "documents/2026/11/{$name}";
        Storage::disk('local')->put($path, "%PDF-1.4\n%{$name}\n%%EOF\n");

        return $path;
    };
});

it('creates, documents and submits a laboratory ingredient in one step', function () {
    $ingredient = app(LabIngredientCreationService::class)->createAndSubmit(
        [
            'company_id' => $this->adherent->company_id,
            'ingredient_ref_id' => $this->ingredientRef->getKey(),
            'supplier_id' => $this->supplier->getKey(),
            'commercial_name' => 'Beurre de karité brut',
        ],
        [[
            'type' => DocumentType::Certificate->value,
            'file_path' => ($this->storedPdf)('certificat-karite.pdf'),
            'original_name' => 'certificat-karite.pdf',
            'received_date' => today()->toDateString(),
        ]],
        $this->adherent,
    );

    expect($ingredient->company_id)->toBe($this->adherent->company_id)
        ->and($ingredient->documents()->count())->toBe(1)
        ->and($ingredient->reviews()->sole()->status)->toBe(IngredientReviewStatus::Submitted)
        ->and($ingredient->reviews()->sole()->submitted_document_ids)->toBe($ingredient->documents()->pluck('id')->all());
});

it('rolls everything back when the documents cannot be submitted', function () {
    expect(fn () => app(LabIngredientCreationService::class)->createAndSubmit(
        [
            'company_id' => $this->adherent->company_id,
            'ingredient_ref_id' => $this->ingredientRef->getKey(),
            'supplier_id' => $this->supplier->getKey(),
            'commercial_name' => 'Huile sans justificatif',
        ],
        [[
            'type' => DocumentType::Other->value,
            'file_path' => ($this->storedPdf)('echange.pdf'),
            'original_name' => 'echange.pdf',
            'received_date' => today()->toDateString(),
        ]],
        $this->adherent,
    ))->toThrow(ValidationException::class);

    expect(LabIngredient::query()->count())->toBe(0)
        ->and(Document::query()->count())->toBe(0)
        ->and(IngredientReview::query()->count())->toBe(0);
});

it('creates and submits an ingredient inline from the formula builder', function () {
    $formula = Formula::factory()->for($this->adherent->company)->create();
    $version = FormulaVersion::factory()->for($formula)->create();
    $line = FormulaLine::factory()->for($version, 'version')->create([
        'ingredient_ref_id' => $this->ingredientRef->getKey(),
        'lab_ingredient_id' => null,
        'percentage' => 100,
    ]);

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');
    $undoRepeaterFake = Repeater::fake();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->callAction(
            TestAction::make('createOption')->schemaComponent("lines.record-{$line->getKey()}.lab_ingredient_id"),
            data: [
                'supplier_id' => $this->supplier->getKey(),
                'commercial_name' => 'Huile de coco vierge',
                'organic_certification_status' => OrganicCertificationStatus::Certified->value,
                'organic_content_percentage' => 98.5,
                'documents' => [[
                    'type' => DocumentType::Certificate->value,
                    'file_path' => UploadedFile::fake()->create('certificat-coco.pdf', 10, 'application/pdf'),
                    'received_date' => today()->toDateString(),
                ]],
            ],
        )
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    $ingredient = LabIngredient::query()->where('commercial_name', 'Huile de coco vierge')->sole();

    expect($ingredient->company_id)->toBe($this->adherent->company_id)
        ->and($ingredient->ingredient_ref_id)->toBe($this->ingredientRef->getKey())
        ->and($ingredient->organic_certification_status)->toBe(OrganicCertificationStatus::Certified)
        ->and($ingredient->reviews()->sole()->submission_snapshot)->toMatchArray(['organic_certification_status' => 'bio_certifie', 'organic_content_percentage' => '98.50'])
        ->and($ingredient->documents()->count())->toBe(1)
        ->and($ingredient->documents()->sole()->original_name)->toBe('certificat-coco.pdf')
        ->and($ingredient->reviews()->sole()->status)->toBe(IngredientReviewStatus::Submitted);
});

it('asks for the organic status when creating an ingredient inline', function () {
    $version = FormulaVersion::factory()->for(Formula::factory()->for($this->adherent->company))->create();
    $line = FormulaLine::factory()->for($version, 'version')->create([
        'ingredient_ref_id' => $this->ingredientRef->getKey(),
        'lab_ingredient_id' => null,
    ]);
    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->callAction(
            TestAction::make('createOption')->schemaComponent("lines.record-{$line->getKey()}.lab_ingredient_id"),
            data: ['supplier_id' => $this->supplier->getKey(), 'commercial_name' => 'Huile sans statut'],
        )
        ->assertHasFormErrors(['organic_certification_status' => 'required']);
});

it('requires at least one document when creating an ingredient inline', function () {
    $formula = Formula::factory()->for($this->adherent->company)->create();
    $version = FormulaVersion::factory()->for($formula)->create();
    $line = FormulaLine::factory()->for($version, 'version')->create([
        'ingredient_ref_id' => $this->ingredientRef->getKey(),
        'lab_ingredient_id' => null,
    ]);

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->callAction(
            TestAction::make('createOption')->schemaComponent("lines.record-{$line->getKey()}.lab_ingredient_id"),
            data: [
                'supplier_id' => $this->supplier->getKey(),
                'commercial_name' => 'Huile sans document',
                'organic_certification_status' => OrganicCertificationStatus::Unknown->value,
                'documents' => [],
            ],
        )
        ->assertHasFormErrors(['documents']);

    expect(LabIngredient::query()->where('commercial_name', 'Huile sans document')->exists())->toBeFalse();
});

it('tells the member why an inline ingredient could not be submitted and leaves no files behind', function () {
    $formula = Formula::factory()->for($this->adherent->company)->create();
    $version = FormulaVersion::factory()->for($formula)->create();
    $line = FormulaLine::factory()->for($version, 'version')->create([
        'ingredient_ref_id' => $this->ingredientRef->getKey(),
        'lab_ingredient_id' => null,
    ]);

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');
    $undoRepeaterFake = Repeater::fake();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->callAction(
            TestAction::make('createOption')->schemaComponent("lines.record-{$line->getKey()}.lab_ingredient_id"),
            data: [
                'supplier_id' => $this->supplier->getKey(),
                'commercial_name' => 'Huile mal documentée',
                'organic_certification_status' => OrganicCertificationStatus::Unknown->value,
                'documents' => [[
                    'type' => DocumentType::Other->value,
                    'file_path' => UploadedFile::fake()->create('echange.pdf', 10, 'application/pdf'),
                    'received_date' => today()->toDateString(),
                ]],
            ],
        )
        ->assertNotified('Ajoutez au moins une fiche technique ou un certificat avant la soumission.');

    $undoRepeaterFake();

    expect(LabIngredient::query()->where('commercial_name', 'Huile mal documentée')->exists())->toBeFalse()
        ->and(Document::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('documents'))->toBe([]);
});

it('removes stored files when the creation service rolls back', function () {
    $path = ($this->storedPdf)('echange-rollback.pdf');

    expect(fn () => app(LabIngredientCreationService::class)->createAndSubmit(
        [
            'company_id' => $this->adherent->company_id,
            'ingredient_ref_id' => $this->ingredientRef->getKey(),
            'supplier_id' => $this->supplier->getKey(),
            'commercial_name' => 'Huile annulée',
        ],
        [['type' => DocumentType::Other->value, 'file_path' => $path, 'received_date' => today()->toDateString()]],
        $this->adherent,
    ))->toThrow(ValidationException::class);

    expect(Storage::disk('local')->exists($path))->toBeFalse();
});

it('does not let a member attach an existing private file by tampering with the upload path', function () {
    $otherCompanyFile = ($this->storedPdf)('dossier-confidentiel.pdf');
    $formula = Formula::factory()->for($this->adherent->company)->create();
    $version = FormulaVersion::factory()->for($formula)->create();
    $line = FormulaLine::factory()->for($version, 'version')->create([
        'ingredient_ref_id' => $this->ingredientRef->getKey(),
        'lab_ingredient_id' => null,
    ]);

    $this->actingAs($this->adherent);
    Filament::setCurrentPanel('portal');
    $undoRepeaterFake = Repeater::fake();

    livewire(EditFormulaVersion::class, ['record' => $version->getRouteKey()])
        ->callAction(
            TestAction::make('createOption')->schemaComponent("lines.record-{$line->getKey()}.lab_ingredient_id"),
            data: [
                'supplier_id' => $this->supplier->getKey(),
                'commercial_name' => 'Huile détournée',
                'organic_certification_status' => OrganicCertificationStatus::Unknown->value,
                'documents' => [[
                    'type' => DocumentType::Certificate->value,
                    'file_path' => [$otherCompanyFile],
                    'received_date' => today()->toDateString(),
                ]],
            ],
        );

    $undoRepeaterFake();

    expect(Document::query()->where('file_path', $otherCompanyFile)->exists())->toBeFalse();
});
