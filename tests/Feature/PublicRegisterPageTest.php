<?php

use App\Livewire\PublicRegister;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Country;
use App\Models\Derogation;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo('2027-03-15 12:00:00');
    Country::factory()->create(['code' => 'FR', 'name_fr' => 'France']);
    $this->open = function (bool $open = true, array $changes = []): void {
        $settings = app(SettingsService::class);
        $settings->update(['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(), 'register_is_open' => $open, ...$changes], User::factory()->admin()->create());
    };
    $this->member = fn (array $company = []): Membership => Membership::factory()->active()->create([
        'company_id' => Company::factory()->create(['usual_name' => 'Le Rucher', 'postal_code' => '46000', 'city' => 'Cahors', 'country_code' => 'FR', ...$company]),
    ]);
    $this->attest = function (Membership $membership, array $product = [], Derogation ...$derogations): AttestationProduct {
        $attestation = Attestation::query()->where('membership_id', $membership->getKey())->first() ?? Attestation::factory()->for($membership)->create();

        return AttestationProduct::factory()->for($attestation)->withDerogations(...$derogations)->create([
            'product_id' => Product::factory()->create(['company_id' => $attestation->company_id, 'name' => 'Savon au miel', 'brand' => 'Le Rucher', 'white_label_client' => null, ...$product]),
        ]);
    };
    // What a visitor's browser sends while typing.
    $this->type = function (TestResponse $page, string $query, int $copies = 1): TestResponse {
        // Each real request starts with a fresh Livewire.
        Livewire::flushState();
        preg_match('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $found);

        return $this->withHeaders(['X-Livewire' => '1'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
            'components' => array_fill(0, $copies, ['snapshot' => html_entity_decode($found[1], ENT_QUOTES), 'updates' => ['q' => $query], 'calls' => []]),
        ]);
    };
});

it('does not exist for visitors and members while it is closed', function () {
    $member = User::factory()->adherent(($this->member)()->company)->create();

    $this->get('/registre')->assertNotFound();
    $this->actingAs($member)->get('/registre')->assertNotFound();
});

it('lets staff check it before it opens, out of reach of search engines', function (string $role) {
    ($this->member)();

    $this->actingAs(User::factory()->{$role}()->create())->get('/registre')
        ->assertOk()
        ->assertSee('Le Rucher')
        ->assertSee('Non publié')
        ->assertSee('<meta name="robots" content="noindex">', false);
})->with(['admin', 'gestionnaire', 'evaluateur']);

it('hides the closed register from a deactivated staff account', function () {
    $this->actingAs(User::factory()->admin()->create(['is_active' => false]))->get('/registre')->assertNotFound();
});

it('shows everyone the members and products once open', function () {
    ($this->open)(changes: ['register_text' => 'Texte <i>choisi</i>']);
    $derogation = Derogation::factory()->create(['expires_at' => '2027-09-30']);
    $membership = ($this->member)(['website' => 'https://www.rucher.test/boutique']);
    ($this->attest)($membership, [], $derogation);
    ($this->attest)($membership, ['name' => 'Baume', 'brand' => 'Ruche & Cie'], Derogation::factory()->create(['is_permanent' => true, 'expires_at' => null]));
    ($this->member)(['usual_name' => 'Maison Tilleul']);

    $this->get('/registre')
        ->assertOk()
        ->assertDontSee('Non publié')
        ->assertDontSee('noindex')
        ->assertSee('Le registre compte 2 adhérents et 2 produits.')
        ->assertSeeInOrder(['Maison Tilleul', 'Aucun produit enregistré pour le moment', 'Le Rucher', 'Cahors, Lot', 'rucher.test', 'Attestation valable jusqu’au 14 mars 2028', 'Baume', 'Marque Ruche &amp; Cie', 'Dérogation permanente', 'Savon au miel', 'Dérogation jusqu’au 30 septembre 2027'], false)
        ->assertSee('href="https://www.rucher.test/boutique"', false)
        ->assertSee('Texte <i>choisi</i>');
});

it('searches from the address, so a result can be shared and works without JavaScript', function () {
    ($this->open)();
    ($this->attest)(($this->member)());
    ($this->member)(['usual_name' => 'Maison Tilleul']);

    $this->get('/registre?q=MIEL')
        ->assertOk()
        ->assertSee('Oui. Savon au miel, de la marque Le Rucher, figure au registre jusqu’au 14 mars 2028.')
        ->assertSee('<mark', false)
        ->assertSee('value="MIEL"', false)
        ->assertDontSee('Maison Tilleul');
});

it('searches while typing', function () {
    ($this->member)();
    ($this->member)(['usual_name' => 'Maison Tilleul']);
    ($this->open)();

    Livewire::test(PublicRegister::class)->assertSee('Maison Tilleul')->set('q', 'rucher')->assertDontSee('Maison Tilleul')->assertSee('est adhérent de l’association');
});

it('escapes what the visitor types, and survives odd addresses', function () {
    ($this->open)();

    $this->get('/registre?q='.urlencode('<script>alert(1)</script>'))->assertOk()->assertDontSee('<script>alert(1)', false);
    $this->get('/registre?q[]=a')->assertOk();
    $this->get('/registre?q='.str_repeat('a', 500))->assertOk()->assertDontSee(str_repeat('a', 101));
    $this->get('/registre?q=%C3%28')->assertOk();
});

it('reveals nothing private in the page or in the data sent to the browser', function () {
    ($this->open)();
    $membership = ($this->member)([
        'legal_name' => 'PRIVE-raison', 'usual_name' => 'Maker Public', 'city' => 'Cahors', 'address_line_1' => 'PRIVE-rue', 'address_line_2' => 'PRIVE-etage', 'region' => 'PRIVE-region',
        'phone' => 'PRIVE-tel', 'email' => 'PRIVE@mail.test', 'linkedin_url' => 'https://PRIVE.linkedin', 'instagram_url' => 'https://PRIVE.insta', 'notes_internal' => 'PRIVE-notes',
    ]);
    Contact::factory()->for($membership->company)->create(['first_name' => 'PRIVE-prenom', 'last_name' => 'PRIVE-nom', 'email' => 'PRIVE@contact.test', 'phone' => 'PRIVE-mobile']);
    Payment::factory()->for($membership)->create(['reference' => 'PRIVE-paiement']);
    $ingredient = LabIngredient::factory()->for($membership->company)->create(['commercial_name' => 'PRIVE-ingredient']);
    $derogation = Derogation::factory()->for($ingredient)->create(['reason' => 'PRIVE-motif', 'conditions' => 'PRIVE-conditions', 'is_permanent' => false, 'expires_at' => '2027-09-30']);
    $line = ($this->attest)($membership, ['name' => 'Savon', 'brand' => 'Marque blanche', 'white_label_client' => 'PRIVE-client', 'notes' => 'PRIVE-produit'], $derogation);

    $page = $this->get('/registre')->assertOk();
    $typed = ($this->type)($page, 'blanche')->assertOk();

    foreach ([$page, $typed] as $response) {
        expect((string) $response->getContent())
            ->toContain('Marque blanche')
            ->toMatch('/rogation<.{1,2}span>/')
            ->not->toContain('30 septembre 2027')
            ->not->toContain('PRIVE')
            ->not->toContain($line->attestation->number)
            ->not->toContain('F-'.$line->product_id);
    }

    // Searching the brand must not bring up its maker.
    expect((string) $typed->getContent())->not->toContain('Maker Public')->not->toContain('Cahors')->not->toContain('14 mars 2028');
});

it('stops answering an open page once the register is closed', function () {
    ($this->open)();
    ($this->member)();
    $page = $this->get('/registre')->assertOk();
    ($this->type)($page, 'rucher')->assertOk();

    ($this->open)(false);
    ($this->type)($page, 'rucher')->assertNotFound();
});

it('limits how often one visitor can ask, while typing too', function () {
    ($this->open)();
    $page = $this->get('/registre')->assertOk();

    foreach (range(1, 119) as $ignored) {
        ($this->type)($page, 'a')->assertOk();
    }

    ($this->type)($page, 'a')->assertTooManyRequests();
    $this->get('/registre')->assertTooManyRequests();
});

it('counts every search of a grouped request', function () {
    ($this->open)();

    ($this->type)($this->get('/registre')->assertOk(), 'a', copies: 120)->assertTooManyRequests();
});

it('leads the home page to the register when open, otherwise to the member sign-in', function () {
    $this->get('/')->assertRedirect(route('filament.portal.auth.login'));
    ($this->open)();
    $this->get('/')->assertRedirect('/registre');
});
