<?php

use App\Enums\AttestationStatus;
use App\Enums\MembershipStatus;
use App\Enums\ProductCommercialStatus;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Country;
use App\Models\Derogation;
use App\Models\Membership;
use App\Models\Product;
use App\Services\PublicRegister\RegisterEntry;
use App\Services\PublicRegister\RegisterProduct;
use App\Services\PublicRegisterService;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    Country::factory()->create(['code' => 'FR', 'name_fr' => 'France']);
    $this->member = function (array $company = [], array $membership = []): Membership {
        $company = Company::factory()->create(['legal_name' => 'Rucher SARL', 'usual_name' => "L'Atelier du Rucher", 'postal_code' => '46000', 'city' => 'Cahors', 'country_code' => 'FR', ...$company]);

        return Membership::factory()->active()->for($company)->create($membership);
    };
    $this->attest = function (Attestation|Membership $target, array $product = [], Derogation ...$derogations): AttestationProduct {
        $attestation = $target instanceof Attestation
            ? $target
            : (Attestation::query()->where('membership_id', $target->getKey())->first() ?? Attestation::factory()->for($target)->create());

        return AttestationProduct::factory()->for($attestation)->withDerogations(...$derogations)->create([
            'product_id' => Product::factory()->create(['company_id' => $attestation->company_id, 'name' => 'Savon au miel', 'brand' => 'Rucher', 'white_label_client' => null, ...$product]),
        ]);
    };
    $this->derogation = fn (array $attributes = []): Derogation => Derogation::factory()->create($attributes);
    $this->entries = fn (): array => app(PublicRegisterService::class)->entries();
    $this->names = fn (): array => array_map(fn (RegisterEntry $entry): string => $entry->name, ($this->entries)());
    $this->products = fn (): array => array_merge(...array_map(
        fn (RegisterEntry $entry): array => array_map(fn (RegisterProduct $product): string => $product->name, $entry->products),
        ($this->entries)(),
    ));
});

it('lists a member with its registered products', function () {
    ($this->attest)(($this->member)(['website' => 'https://www.atelier-du-rucher.test/boutique']));

    $entry = ($this->entries)()[0];
    expect($entry->name)->toBe("L'Atelier du Rucher")
        ->and($entry->isMember)->toBeTrue()
        ->and($entry->town)->toBe('Cahors')
        ->and($entry->area)->toBe('Lot')
        ->and($entry->website)->toBe('https://www.atelier-du-rucher.test/boutique')
        ->and($entry->websiteLabel())->toBe('atelier-du-rucher.test')
        ->and($entry->attestedUntil?->toDateString())->toBe('2028-03-14')
        ->and($entry->products)->toHaveCount(1)
        ->and($entry->products[0]->name)->toBe('Savon au miel')
        ->and($entry->products[0]->brand)->toBe('Rucher')
        ->and($entry->products[0]->hasDerogation)->toBeFalse();
});

it('uses the legal name when there is no usual name, and lists members without products', function () {
    ($this->member)(['usual_name' => null]);

    expect(($this->names)())->toBe(['Rucher SARL'])
        ->and(($this->products)())->toBe([])
        ->and(($this->entries)()[0]->attestedUntil)->toBeNull();
});

it('hides companies that are not current, listed members', function (Closure $arrange) {
    $arrange->call($this);

    expect(($this->entries)())->toBe([]);
})->with([
    'never a member' => [fn () => Company::factory()->create()],
    'pending' => [fn () => Membership::factory()->create()],
    'terminated' => [fn () => Membership::query()->whereKey(($this->member)()->getKey())->update(['status' => MembershipStatus::Terminated])],
    'not started' => [fn () => ($this->member)(membership: ['starts_on' => '2027-03-16', 'ends_on' => '2028-03-15'])],
    'deleted company' => [fn () => ($this->member)()->company->delete()],
    'not listed' => [fn () => ($this->member)(['is_listed_publicly' => false])],
]);

it('keeps a member until the end of its last day in Paris', function () {
    ($this->member)(membership: ['starts_on' => '2026-07-11', 'ends_on' => '2027-07-10']);

    $this->travelTo('2027-07-10 21:59:00');
    expect(($this->entries)())->toHaveCount(1);
    $this->travelTo('2027-07-10 22:01:00');
    expect(($this->entries)())->toBe([]);
});

it('leaves out products that are no longer covered', function (Closure $arrange) {
    $membership = ($this->member)();
    $line = ($this->attest)($membership);
    $arrange->call($this, $line);

    expect(($this->names)())->toHaveCount(1)->and(($this->products)())->toBe([]);
})->with([
    'suspended' => [fn (AttestationProduct $line) => $line->product->update(['commercial_status' => ProductCommercialStatus::Suspendu])],
    'withdrawn' => [fn (AttestationProduct $line) => $line->product->update(['commercial_status' => ProductCommercialStatus::Retire])],
    'attestation revoked' => [fn (AttestationProduct $line) => Attestation::query()->whereKey($line->attestation_id)->update(['status' => AttestationStatus::Revoked])],
    'attestation replaced' => [fn (AttestationProduct $line) => Attestation::query()->whereKey($line->attestation_id)->update(['status' => AttestationStatus::Replaced])],
    'attestation expired' => [fn (AttestationProduct $line) => Attestation::query()->whereKey($line->attestation_id)->update(['valid_until' => '2027-03-14'])],
    'attestation not started' => [fn (AttestationProduct $line) => Attestation::query()->whereKey($line->attestation_id)->update(['valid_from' => '2027-03-16'])],
]);

it('does not show a product that is on no attestation', function () {
    Product::factory()->for(($this->member)()->company)->create();

    expect(($this->products)())->toBe([]);
});

it('ignores an attestation left over from a terminated membership', function () {
    $old = ($this->member)();
    ($this->attest)($old);
    Membership::query()->whereKey($old->getKey())->update(['status' => MembershipStatus::Terminated]);
    Membership::factory()->active()->for($old->company)->create();

    expect(($this->names)())->toHaveCount(1)->and(($this->products)())->toBe([]);
});

it('shows what the attestation says, not later changes to the product', function () {
    ($this->attest)(($this->member)())->product->update(['name' => 'Autre nom', 'brand' => 'Autre marque']);

    expect(($this->entries)()[0]->products[0])->name->toBe('Savon au miel')->brand->toBe('Rucher');
});

it('shows a derogation until the end of its last day in Paris, then drops the product', function () {
    $early = ($this->derogation)(['expires_at' => '2027-07-10']);
    $late = ($this->derogation)(['expires_at' => '2027-09-30']);
    $permanent = ($this->derogation)(['is_permanent' => true, 'expires_at' => null]);
    ($this->attest)(($this->member)(), [], $permanent, $late, $early);

    $product = ($this->entries)()[0]->products[0];
    expect($product->hasDerogation)->toBeTrue()
        ->and($product->derogationUntil?->toDateString())->toBe('2027-07-10');

    $this->travelTo('2027-07-10 21:59:00');
    expect(($this->products)())->toHaveCount(1);
    $this->travelTo('2027-07-10 22:01:00');
    expect(($this->products)())->toBe([]);
});

it('shows a permanent derogation without a date', function () {
    ($this->attest)(($this->member)(), [], ($this->derogation)(['is_permanent' => true, 'expires_at' => null]));

    expect(($this->entries)()[0]->products[0])->hasDerogation->toBeTrue()->derogationUntil->toBeNull();
});

it('drops a product as soon as one of its derogations is lifted', function () {
    $lifted = ($this->derogation)();
    ($this->attest)(($this->member)(), [], ($this->derogation)(), $lifted);
    Derogation::query()->whereKey($lifted->getKey())->update(['lifted_at' => now()]);

    expect(($this->products)())->toBe([]);
});

it('lists a white-label product under its brand, without anything that leads to its maker', function () {
    $membership = ($this->member)(['website' => 'https://rucher.test']);
    ($this->attest)($membership);
    ($this->attest)($membership, ['name' => 'Baume doux', 'brand' => 'Marque du client', 'white_label_client' => 'Client secret SA']);

    $brand = collect(($this->entries)())->sole(fn (RegisterEntry $entry): bool => ! $entry->isMember);
    expect($brand->name)->toBe('Marque du client')
        ->and($brand->products)->toHaveCount(1)
        ->and($brand->products[0]->name)->toBe('Baume doux')
        ->and([$brand->town, $brand->area, $brand->website])->toBe([null, null, null])
        // The same end date as the maker's entry would give the maker away.
        ->and($brand->attestedUntil)->toBeNull()
        ->and(serialize($brand))->not->toContain('Rucher')->not->toContain('Cahors')->not->toContain('secret')
        ->and(($this->products)())->toHaveCount(2);
});

it('says that a white-label product has a derogation, but never until when', function (?string $expiresAt) {
    $membership = ($this->member)();
    $derogation = ($this->derogation)(['is_permanent' => $expiresAt === null, 'expires_at' => $expiresAt]);
    ($this->attest)($membership, [], $derogation);
    ($this->attest)($membership, ['name' => 'Baume doux', 'brand' => 'Marque du client', 'white_label_client' => 'Client SA'], $derogation);

    [$brand, $maker] = collect(($this->entries)())->sortBy(fn (RegisterEntry $entry): bool => $entry->isMember)->values()->all();

    // The same end date, or the same « permanente », on the maker's entry would give the maker away.
    expect($brand->products[0]->derogationLabel())->toBe('Dérogation')
        ->and($brand->products[0]->derogationUntil)->toBeNull()
        ->and(serialize($brand))->not->toContain('2027-09-30')
        ->and($maker->products[0]->derogationLabel())->toBe($expiresAt === null ? 'Dérogation permanente' : 'Dérogation jusqu’au 30 septembre 2027');
})->with(['dated' => ['2027-09-30'], 'permanent' => [null]]);

it('treats a product as white label as soon as a client is recorded, even after the attestation', function () {
    ($this->attest)(($this->member)())->product->update(['white_label_client' => 'Client SA']);

    expect(($this->names)())->toBe(["L'Atelier du Rucher", 'Rucher']);
});

it('treats a product as white label when only the attestation names a client', function () {
    ($this->attest)(($this->member)(), ['white_label_client' => 'Client SA'])->product->update(['white_label_client' => null]);

    expect(($this->names)())->toBe(["L'Atelier du Rucher", 'Rucher']);
});

it('keeps a whole brand away from its maker when one of its products has a client', function (ProductCommercialStatus $status) {
    $membership = ($this->member)();
    ($this->attest)($membership, ['name' => 'Avec client', 'brand' => 'Élan', 'white_label_client' => 'X', 'commercial_status' => $status]);
    ($this->attest)($membership, ['name' => 'Client oublié', 'brand' => 'ELAN']);

    $maker = collect(($this->entries)())->sole(fn (RegisterEntry $entry): bool => $entry->isMember);
    expect($maker->products)->toBe([])->and(($this->products)())->toContain('Client oublié');
})->with([ProductCommercialStatus::Commercialise, ProductCommercialStatus::Suspendu]);

it('shows a product from the first to the last day of its attestation, in Paris', function () {
    $membership = ($this->member)(membership: ['starts_on' => '2026-07-11', 'ends_on' => '2027-12-31']);
    ($this->attest)($membership);
    Attestation::query()->update(['valid_from' => '2027-04-02', 'valid_until' => '2027-07-10']);

    $shownAt = function (string $moment): int {
        $this->travelTo($moment);

        return count(($this->products)());
    };
    expect($shownAt('2027-04-01 21:59:00'))->toBe(0)
        ->and($shownAt('2027-04-01 22:01:00'))->toBe(1)
        ->and($shownAt('2027-07-10 21:59:00'))->toBe(1)
        ->and($shownAt('2027-07-10 22:01:00'))->toBe(0);
});

it('gathers the white-label products of one brand, whoever makes them', function () {
    ($this->attest)(($this->member)(), ['name' => 'B', 'brand' => 'Élan', 'white_label_client' => 'X']);
    ($this->attest)(($this->member)(['usual_name' => 'Autre']), ['name' => 'A', 'brand' => 'elan', 'white_label_client' => 'X']);

    $brands = array_values(array_filter(($this->entries)(), fn (RegisterEntry $entry): bool => ! $entry->isMember));
    expect($brands)->toHaveCount(1)
        ->and(array_map(fn (RegisterProduct $product): string => $product->name, $brands[0]->products))->toBe(['A', 'B']);
});

it('sorts names without their article, accents or capitals', function () {
    foreach (['Les Savons du Marais', 'élan vert', "L'Atelier", 'La Cuve', 'Le Bain', 'Lavande', 'L’Écume'] as $name) {
        ($this->member)(['usual_name' => $name]);
    }

    expect(($this->names)())->toBe(["L'Atelier", 'Le Bain', 'La Cuve', 'L’Écume', 'élan vert', 'Lavande', 'Les Savons du Marais']);
});

it('finds the département from the postcode', function (?string $postcode, ?string $area) {
    ($this->member)(['postal_code' => $postcode, 'city' => 'Ville']);

    expect(($this->entries)()[0]->area)->toBe($area);
})->with([
    ['01000', 'Ain'], ['13 200', 'Bouches-du-Rhône'], ['20000', 'Corse-du-Sud'], ['20137', 'Corse-du-Sud'], ['20200', 'Haute-Corse'],
    ['20600', 'Haute-Corse'], ['97400', 'La Réunion'], ['98800', 'Nouvelle-Calédonie'], ['99999', null], ['123', null], [null, null],
]);

it('shows the country outside France, and never repeats the town', function () {
    Country::factory()->create(['code' => 'BE', 'name_fr' => 'Belgique']);
    ($this->member)(['usual_name' => 'A', 'country_code' => 'BE', 'postal_code' => '13000', 'city' => 'Namur']);
    ($this->member)(['usual_name' => 'B', 'postal_code' => '75011', 'city' => 'Paris']);

    expect(($this->entries)())
        ->{0}->area->toBe('Belgique')
        ->{1}->town->toBe('Paris')
        ->{1}->area->toBeNull();
});

it('only links to ordinary web addresses', function (?string $website, ?string $shown) {
    ($this->member)(['website' => $website]);

    expect(($this->entries)()[0]->website)->toBe($shown);
})->with([
    ['http://rucher.test', 'http://rucher.test'],
    ['HTTPS://rucher.test', 'HTTPS://rucher.test'],
    ['javascript:alert(1)', null],
    ['javascript://rucher.test/%0aalert(1)', null],
    ['data:text/html,x', null],
    ['rucher.test', null],
    ['https://', null],
    ['https://nouvellecosmetique.org@autre.test', null],
    ['', null],
    [null, null],
]);

it('reads the register with the same number of queries whatever its size', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->entries)();

        return count(DB::getQueryLog());
    };

    ($this->attest)(($this->member)(), [], ($this->derogation)());
    $small = $count();
    foreach (range(1, 4) as $i) {
        $membership = ($this->member)();
        ($this->attest)($membership, [], ($this->derogation)());
        ($this->attest)($membership, [], ($this->derogation)());
    }

    expect($count())->toBe($small)->toBeLessThan(10);
});
