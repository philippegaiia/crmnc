<?php

use App\Enums\AttestationStatus;
use App\Enums\DocumentType;
use App\Enums\FormulaVersionStatus;
use App\Enums\ProductCommercialStatus;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Document;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Product;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\AttestationPdfRenderer;
use App\Services\MembershipActivationService;
use App\Services\SettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->admin = User::factory()->admin()->create();
    $this->company = Company::factory()->create(['legal_name' => 'Savonnerie <b>des</b> Alpilles']);
    $this->membership = Membership::factory()->active()->for($this->company)->create();
    $this->attestations = app(AttestationIssuanceService::class);

    $this->configure = function (array $changes = []): void {
        $settings = app(SettingsService::class);
        $settings->update([
            'sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(),
            'association_address' => "1 rue des Fleurs\n13000 Marseille", 'signatory_name' => 'Michel Martin', 'signatory_role' => 'Président', ...$changes,
        ], $this->admin);
    };
    ($this->configure)();

    // Accepted through a permanent or temporary derogation: the shortest way to an eligible product.
    $this->eligible = function (?Company $company = null, array $product = [], ?string $expiresAt = null): Product {
        $company ??= $this->company;
        $ingredient = LabIngredient::factory()->for($company)->create();
        Derogation::factory()->for($ingredient)->create(['is_permanent' => $expiresAt === null, 'expires_at' => $expiresAt, 'reason' => 'Motif interne']);
        $version = FormulaVersion::factory()->for(Formula::factory()->for($company)->state(['internal_code' => 'F-'.fake()->unique()->numberBetween(1, 9999)]))->create();
        FormulaLine::factory()->for($version, 'version')->create(['ingredient_ref_id' => $ingredient->ingredient_ref_id, 'lab_ingredient_id' => $ingredient->getKey(), 'percentage' => 100]);
        FormulaVersion::query()->whereKey($version->getKey())->update(['submitted_at' => now(), 'workflow_status' => FormulaVersionStatus::Accepte]);

        return Product::factory()->for($company)->create(['current_formula_version_id' => $version->getKey(), 'name' => 'Savon doux', ...$product]);
    };
    $this->issue = fn (Product ...$products): Attestation => $this->attestations
        ->issue($this->membership, $this->manager, array_map(fn (Product $product): int => $product->getKey(), $products));
});

it('issues a numbered attestation with its snapshot and a private PDF', function () {
    $product = ($this->eligible)(expiresAt: '2027-09-30');
    $attestation = ($this->issue)($product);
    $line = $attestation->products()->sole();
    $document = $attestation->document;

    expect($attestation->number)->toBe('NC-2027-0001')
        ->and($attestation->status)->toBe(AttestationStatus::Issued)
        ->and($attestation->issued_by)->toBe($this->manager->getKey())
        ->and($attestation->valid_from->toDateString())->toBe('2027-03-15')
        ->and($attestation->valid_until->toDateString())->toBe('2028-03-14')
        ->and($attestation->snapshot['company']['legal_name'])->toBe('Savonnerie <b>des</b> Alpilles')
        ->and($attestation->snapshot['association']['signatory_name'])->toBe('Michel Martin')
        ->and($line->snapshot['name'])->toBe('Savon doux')
        ->and($line->snapshot['derogations'][0])->toMatchArray(['expires_at' => '2027-09-30', 'reason' => 'Motif interne'])
        ->and($document->type)->toBe(DocumentType::Attestation)
        ->and($document->mime_type)->toBe('application/pdf')
        ->and($document->original_name)->toBe('NC-2027-0001.pdf');

    Storage::disk('local')->assertExists($document->file_path);
    expect(Storage::disk('local')->get($document->file_path))->toStartWith('%PDF-');
});

it('shows derogations without naming the ingredient, and escapes names', function () {
    $product = ($this->eligible)(expiresAt: '2027-09-30');
    $attestation = ($this->issue)($product);
    $html = app(AttestationPdfRenderer::class)->html($attestation);
    $ingredient = LabIngredient::query()->firstOrFail();

    expect($html)->toContain('NC-2027-0001', 'Accepté avec dérogation', '30/09/2027', '14/03/2028', '15/03/2027', 'Michel Martin', 'Savonnerie &lt;b&gt;des&lt;/b&gt; Alpilles')
        ->not->toContain($ingredient->commercial_name)
        ->not->toContain('Motif interne')
        ->not->toContain('APERÇU');
});

it('never changes after later changes to the product, company or settings', function () {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);
    $before = app(AttestationPdfRenderer::class)->html($attestation);
    $file = Storage::disk('local')->get($attestation->document->file_path);

    $product->update(['name' => 'Nouveau nom']);
    $this->company->update(['legal_name' => 'Autre raison sociale']);
    ($this->configure)(['signatory_name' => 'Quelqu’un d’autre', 'attestation_wording' => 'Nouveau texte']);

    $fresh = Attestation::query()->whereKey($attestation->getKey())->firstOrFail();
    expect(app(AttestationPdfRenderer::class)->html($fresh))->toBe($before)
        ->and(hash('sha256', Storage::disk('local')->get($fresh->document->file_path)))->toBe($fresh->document->sha256)
        ->and(Storage::disk('local')->get($fresh->document->file_path))->toBe($file);
});

it('numbers in sequence and restarts with the Paris year', function () {
    $number = function (): string {
        $company = Company::factory()->create();
        $membership = Membership::factory()->active()->for($company)->create();

        return $this->attestations->issue($membership, $this->manager, [($this->eligible)($company)->getKey()])->number;
    };

    expect($number())->toBe('NC-2027-0001')->and($number())->toBe('NC-2027-0002');

    $this->travelTo('2027-12-31 22:59:00');
    expect($number())->toBe('NC-2027-0003');
    $this->travelTo('2027-12-31 23:30:00');
    expect($number())->toBe('NC-2028-0001');
});

it('leaves no number, row or file behind when issuing fails', function () {
    $product = ($this->eligible)();
    Document::creating(fn () => throw new RuntimeException('disque plein'));

    expect(fn () => ($this->issue)($product))->toThrow(RuntimeException::class)
        ->and(Attestation::query()->count())->toBe(0)
        ->and(AttestationProduct::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses products that cannot be attested', function (Closure $makeProduct) {
    $product = $makeProduct->call($this);

    expect(fn () => $this->attestations->issue($this->membership, $this->manager, [($this->eligible)()->getKey(), $product->getKey()]))
        ->toThrow(ValidationException::class)
        ->and($this->attestations->eligibleProducts($this->company)->contains($product))->toBeFalse();
})->with([
    'another company' => [fn () => ($this->eligible)(Company::factory()->create())],
    'no formula' => [fn () => Product::factory()->for($this->company)->create()],
    'suspended' => [fn () => ($this->eligible)(product: ['commercial_status' => ProductCommercialStatus::Suspendu])],
    'withdrawn' => [fn () => ($this->eligible)(product: ['commercial_status' => ProductCommercialStatus::Retire])],
    'expired derogation' => [fn () => ($this->eligible)(expiresAt: '2027-03-14')],
]);

it('refuses an empty list, missing association details and a second attestation', function () {
    $product = ($this->eligible)();
    expect(fn () => ($this->issue)())->toThrow(ValidationException::class);

    ($this->configure)(['signatory_name' => '']);
    expect(fn () => ($this->issue)($product))->toThrow(ValidationException::class, 'Paramètres');

    ($this->configure)();
    ($this->issue)($product);
    expect(fn () => ($this->issue)($product))->toThrow(ValidationException::class, 'NC-2027-0001');
});

it('needs a membership that is active today', function (array $state) {
    $membership = Membership::factory()->create(['company_id' => $this->company->getKey(), ...$state]);

    expect(fn () => $this->attestations->issue($membership, $this->manager, [($this->eligible)()->getKey()]))->toThrow(ValidationException::class);
})->with([
    'pending' => [['status' => 'en_attente']],
    'expired' => [['status' => 'active', 'starts_on' => '2026-03-14', 'ends_on' => '2027-03-14']],
    'upcoming' => [['status' => 'active', 'starts_on' => '2027-03-16', 'ends_on' => '2028-03-15']],
    'terminated' => [['status' => 'resiliee', 'terminated_on' => '2027-03-15']],
]);

it('replaces an attestation with a new number and a fresh snapshot', function () {
    $product = ($this->eligible)();
    $first = ($this->issue)($product);
    $product->update(['name' => 'Nom corrigé']);

    expect(fn () => $this->attestations->replace($first, $this->manager, [$product->getKey()], ' '))->toThrow(ValidationException::class)
        ->and(fn () => $this->attestations->replace($first, $this->manager, [], 'Nom'))->toThrow(ValidationException::class)
        ->and($first->refresh()->status)->toBe(AttestationStatus::Issued);

    $second = $this->attestations->replace($first, $this->manager, [$product->getKey()], 'Nom mal orthographié');

    expect($second->number)->toBe('NC-2027-0002')
        ->and($second->replaces_id)->toBe($first->getKey())
        ->and($second->replacement_reason)->toBe('Nom mal orthographié')
        ->and($second->products()->sole()->snapshot['name'])->toBe('Nom corrigé')
        ->and($first->refresh()->status)->toBe(AttestationStatus::Replaced)
        ->and($first->products()->sole()->snapshot['name'])->toBe('Savon doux')
        ->and(fn () => $this->attestations->replace($first, $this->manager, [$product->getKey()], 'Encore'))->toThrow(ValidationException::class)
        ->and(fn () => $this->attestations->revoke($first, $this->manager, 'Encore'))->toThrow(ValidationException::class);
});

it('revokes with a reason, even after termination, and allows a new one', function () {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);

    expect(fn () => $this->attestations->revoke($attestation, $this->manager, ''))->toThrow(ValidationException::class);
    $this->attestations->revoke($attestation, $this->manager, 'Erreur');

    expect($attestation->refresh()->status)->toBe(AttestationStatus::Revoked)
        ->and($attestation->revoked_by)->toBe($this->manager->getKey())
        ->and(fn () => $this->attestations->revoke($attestation, $this->manager, 'Encore'))->toThrow(ValidationException::class);

    $next = ($this->issue)($product);
    app(MembershipActivationService::class)->terminate($this->membership, $this->manager, '2027-03-15', 'Départ');

    expect($next->refresh()->status)->toBe(AttestationStatus::Issued)
        ->and($this->attestations->revoke($next, $this->manager, 'Départ')->status)->toBe(AttestationStatus::Revoked);
});

it('can not be edited or deleted, and keeps its product', function () {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);
    $line = $attestation->products()->sole();

    expect(fn () => $attestation->update(['number' => 'X']))->toThrow(ValidationException::class)
        ->and(fn () => $attestation->refresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => $line->update(['snapshot' => []]))->toThrow(ValidationException::class)
        ->and(fn () => $line->refresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => AttestationProduct::query()->create(['attestation_id' => $attestation->getKey(), 'product_id' => ($this->eligible)()->getKey(), 'snapshot' => []]))->toThrow(ValidationException::class)
        ->and(fn () => $attestation->document->update(['original_name' => 'x.pdf']))->toThrow(ValidationException::class)
        ->and(fn () => $attestation->document->refresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => Document::factory()->for($attestation, 'documentable')->create())->toThrow(ValidationException::class)
        ->and(fn () => $product->delete())->toThrow(ValidationException::class)
        ->and($this->manager->can('delete', $product))->toBeFalse();
});

it('allows one issued attestation per membership at database level', function () {
    $attestation = ($this->issue)(($this->eligible)());

    expect(fn () => DB::table('attestations')->insert([
        ...collect(DB::table('attestations')->find($attestation->getKey()))->except('id')->all(), 'number' => 'NC-2027-0009', 'sequence' => 9,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('previews without storing anything', function () {
    $pdf = $this->attestations->preview($this->membership, $this->manager, [($this->eligible)()->getKey()]);

    expect($pdf)->toStartWith('%PDF-')
        ->and(Attestation::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('reserves issuing, replacing and revoking for administrators and managers', function (string $role) {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);
    $user = $role === 'adherent' ? User::factory()->adherent($this->company)->create() : User::factory()->evaluateur()->create();

    expect(fn () => $this->attestations->issue($this->membership, $user, [$product->getKey()]))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->attestations->preview($this->membership, $user, [$product->getKey()]))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->attestations->replace($attestation, $user, [$product->getKey()], 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->attestations->revoke($attestation, $user, 'x'))->toThrow(AuthorizationException::class);
})->with(['evaluateur', 'adherent']);

it('serves the PDF only to people allowed to read it', function () {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);
    $url = route('attestations.download', $attestation);
    $member = User::factory()->adherent($this->company)->create();

    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->adherent()->create())->get($url)->assertForbidden();
    $this->actingAs(User::factory()->gestionnaire()->create(['is_active' => false]))->get($url)->assertForbidden();
    $this->actingAs(User::factory()->evaluateur()->create())->get($url)->assertOk();
    $this->actingAs($member)->get($url)->assertOk()->assertDownload('NC-2027-0001.pdf');

    $this->attestations->revoke($attestation, $this->manager, 'Erreur');
    $this->actingAs($member)->get($url)->assertForbidden();
    $this->actingAs($this->manager)->get($url)->assertOk();
});

it('refuses to issue or replace for a deleted company', function () {
    $product = ($this->eligible)();
    $attestation = ($this->issue)($product);
    $this->company->delete();

    expect(fn () => $this->attestations->replace($attestation, $this->manager, [$product->getKey()], 'Nom'))->toThrow(ValidationException::class, 'supprimée')
        ->and($attestation->refresh()->status)->toBe(AttestationStatus::Issued);
    $this->attestations->revoke($attestation, $this->manager, 'Société supprimée');
    expect(fn () => ($this->issue)($product))->toThrow(ValidationException::class, 'supprimée');
});

it('never lets a user who issued or revoked an attestation be deleted', function () {
    $revoker = User::factory()->gestionnaire()->create();
    $attestation = ($this->issue)(($this->eligible)());
    expect($this->admin->can('delete', $this->manager))->toBeFalse()->and($this->admin->can('delete', $revoker))->toBeTrue();

    $this->attestations->revoke($attestation, $revoker, 'Erreur');
    expect($this->admin->can('delete', $revoker))->toBeFalse();
});

it('stays in force after a derogation it relied on expires', function () {
    $attestation = ($this->issue)(($this->eligible)(expiresAt: '2027-04-01'));
    $before = app(AttestationPdfRenderer::class)->html($attestation);
    $this->travelTo('2027-05-01 12:00:00');

    $fresh = Attestation::query()->whereKey($attestation->getKey())->firstOrFail();
    expect($fresh->status)->toBe(AttestationStatus::Issued)->and(app(AttestationPdfRenderer::class)->html($fresh))->toBe($before);
});

it('no longer serves a replaced attestation to its member', function () {
    $product = ($this->eligible)();
    $first = ($this->issue)($product);
    $second = $this->attestations->replace($first, $this->manager, [$product->getKey()], 'Nom');
    $this->actingAs(User::factory()->adherent($this->company)->create());

    $this->get(route('attestations.download', $first))->assertForbidden();
    $this->get(route('attestations.download', $second))->assertOk();
});

it('marks the preview and gives it no number', function () {
    $attestation = ($this->issue)(($this->eligible)());

    expect(app(AttestationPdfRenderer::class)->html($attestation, isPreview: true))->toContain('APERÇU')->not->toContain('NC-2027-0001');
});

it('restores the old attestation and removes the new file when replacing fails late', function () {
    $product = ($this->eligible)();
    $first = ($this->issue)($product);
    Document::creating(fn () => throw new RuntimeException('disque plein'));

    expect(fn () => $this->attestations->replace($first, $this->manager, [$product->getKey()], 'Nom'))->toThrow(RuntimeException::class)
        ->and($first->refresh()->status)->toBe(AttestationStatus::Issued)
        ->and(Attestation::query()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([$first->document->file_path]);
});
