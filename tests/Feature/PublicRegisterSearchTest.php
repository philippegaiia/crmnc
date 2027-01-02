<?php

use App\Services\PublicRegister\RegisterEntry;
use App\Services\PublicRegister\RegisterProduct;
use App\Services\PublicRegisterSearch;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $date = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day);
    $this->register = [
        new RegisterEntry('L’Atelier du Rucher', true, [
            new RegisterProduct('Savon au miel', 'L’Atelier du Rucher'),
            new RegisterProduct('Baume à la propolis', 'L’Atelier du Rucher', true, $date('2027-09-30')),
            new RegisterProduct('Lait de toilette', 'Ruche & Cie'),
        ], 'Cahors', 'Lot', null, $date('2028-03-14')),
        new RegisterEntry('La Cuve à Froid', true, [
            new RegisterProduct('Savon miel-cœur d’avoine', 'La Cuve à Froid', true),
            new RegisterProduct('Stick solaire', 'La Cuve à Froid', true, $date('2029-01-01')),
        ], 'Arles', 'Bouches-du-Rhône', null, $date('2027-06-01')),
        new RegisterEntry('Maison Tilleul', true, [], null, null, null, null),
        new RegisterEntry('Douce Heure', false, [
            new RegisterProduct('Gel au miel', 'Douce Heure'),
            (new RegisterProduct('Crème de nuit', 'Douce Heure', true, $date('2027-10-01')))->withoutDerogationPeriod(),
        ]),
    ];
    $this->ask = fn (string $query) => app(PublicRegisterSearch::class)->search($this->register, $query);
});

it('answers in a sentence', function (string $query, string $answer) {
    // The page uses non-breaking spaces inside the quotation marks.
    expect(str_replace("\u{A0}", ' ', ($this->ask)($query)->answer))->toBe($answer);
})->with([
    'nothing typed' => ['', 'Le registre compte 3 adhérents et 7 produits.'],
    'only spaces' => ['   ', 'Le registre compte 3 adhérents et 7 produits.'],
    'one product' => ['savon rucher', 'Oui. Savon au miel, de la marque L’Atelier du Rucher, figure au registre jusqu’au 14 mars 2028.'],
    'one product, first of the month, permanent derogation' => ['avoine', 'Oui. Savon miel-cœur d’avoine, de la marque La Cuve à Froid, figure au registre jusqu’au 1er juin 2027, avec une dérogation permanente.'],
    'derogation ending first' => ['propolis', 'Oui. Baume à la propolis, de la marque L’Atelier du Rucher, figure au registre avec une dérogation jusqu’au 30 septembre 2027.'],
    'attestation ending first' => ['stick', 'Oui. Stick solaire, de la marque La Cuve à Froid, figure au registre jusqu’au 1er juin 2027, avec une dérogation.'],
    'white label' => ['gel', 'Oui. Gel au miel, de la marque Douce Heure, figure au registre.'],
    'white label with a derogation' => ['crème de nuit', 'Oui. Crème de nuit, de la marque Douce Heure, figure au registre, avec une dérogation.'],
    'several products of members' => ['savon', '2 produits correspondent à « savon », chez 2 adhérents.'],
    'several products with a brand' => ['miel', '3 produits correspondent à « miel », chez 2 adhérents et sous 1 autre marque.'],
    'a member' => ['rucher', 'L’Atelier du Rucher, à Cahors, est adhérent de l’association. 3 produits enregistrés.'],
    'a member without products or town' => ['tilleul', 'Maison Tilleul est adhérent de l’association. Aucun produit enregistré pour le moment.'],
    'a white-label brand' => ['douce heure', 'La marque Douce Heure a 2 produits au registre, fabriqués par un adhérent de l’association.'],
    'nothing' => ['  Xyz <b> ', '« Xyz <b> » ne figure pas au registre. Vérifiez l’orthographe sur l’emballage, ou cherchez seulement le nom de la marque.'],
    'only signs' => ['!?', '« !? » ne figure pas au registre. Vérifiez l’orthographe sur l’emballage, ou cherchez seulement le nom de la marque.'],
]);

it('ignores accents, capitals, apostrophes, hyphens and word order', function (string $query) {
    expect(($this->ask)($query)->entries)->toHaveCount(1)
        ->and(($this->ask)($query)->entries[0]->name)->toBe('La Cuve à Froid');
})->with(['CUVE A FROID', "coeur d'avoine", 'cœur d’avoine', 'froid cuve', 'arles', 'bouches du rhone', 'Bouches-du-Rhône']);

it('matches the start of words, not text inside them', function () {
    expect(($this->ask)('ume')->entries)->toBe([])
        ->and(($this->ask)('lai toil')->answer)->toStartWith('Oui. Lait de toilette');
});

it('shows every entry when nothing is typed and none when nothing matches', function () {
    expect(($this->ask)('')->entries)->toBe($this->register)
        ->and(($this->ask)('xyz')->entries)->toBe([]);
});

it('marks the matching products but keeps the others of the same member', function () {
    $result = ($this->ask)('propolis');

    expect($result->entries[0]->products)->toHaveCount(3)
        ->and($result->matches($result->entries[0]->products[1]))->toBeTrue()
        ->and($result->matches($result->entries[0]->products[0]))->toBeFalse();
});

it('marks products sold under another brand than the member', function () {
    expect(($this->ask)('ruche cie')->answer)->toStartWith('Oui. Lait de toilette, de la marque Ruche & Cie,');
});

it('uses the singular and says when the register is empty', function () {
    $search = app(PublicRegisterSearch::class);
    $one = [new RegisterEntry('Zoé', true, [new RegisterProduct('Savon', 'Zoé')])];

    expect($search->search([], '')->answer)->toBe('Le registre ne compte encore aucun adhérent.')
        ->and($search->search($one, '')->answer)->toBe('Le registre compte 1 adhérent et 1 produit.')
        ->and($search->search($one, 'zoe')->answer)->toBe('Zoé est adhérent de l’association. 1 produit enregistré.')
        ->and($search->search([new RegisterEntry('A', true)], '')->answer)->toBe('Le registre compte 1 adhérent et aucun produit.')
        ->and($search->search([new RegisterEntry('Zoé', false, [new RegisterProduct('Savon', 'Zoé')])], 'zoe')->answer)
        ->toBe('La marque Zoé a 1 produit au registre, fabriqué par un adhérent de l’association.');
});

it('counts members and brands that share a place or a word', function () {
    $search = app(PublicRegisterSearch::class);
    $entries = [new RegisterEntry('Lys blanc', true), new RegisterEntry('Lys noir', true), new RegisterEntry('Lys', false)];

    expect($search->search($entries, 'lys')->answer)->toBe("2 adhérents et 1 marque correspondent à «\u{A0}lys\u{A0}».")
        ->and($search->search(array_slice($entries, 0, 2), 'lys')->answer)->toBe("2 adhérents correspondent à «\u{A0}lys\u{A0}».");
});

it('contracts the article of a town', function (string $town, string $expected) {
    $entry = new RegisterEntry('Zoé', true, [], $town);

    expect(app(PublicRegisterSearch::class)->search([$entry], 'zoe')->answer)->toStartWith("Zoé, {$expected}, est adhérent");
})->with([['Le Havre', 'au Havre'], ['Les Sables-d’Olonne', 'aux Sables-d’Olonne'], ['LE MANS', 'au MANS'], ['La Rochelle', 'à La Rochelle'], ['Lens', 'à Lens']]);
