<?php

namespace App\Services;

use App\Services\PublicRegister\RegisterEntry;
use App\Services\PublicRegister\RegisterProduct;
use App\Services\PublicRegister\RegisterResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Finds entries of the public register and answers the visitor in a sentence.
 */
class PublicRegisterSearch
{
    /**
     * Comparable form of a text: no accents, capitals, apostrophes or hyphens.
     */
    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }

    /**
     * @param  list<RegisterEntry>  $register
     */
    public function search(array $register, string $query): RegisterResult
    {
        $query = trim($query);

        if ($query === '') {
            return new RegisterResult($this->overview($register), $register);
        }

        $words = array_filter(explode(' ', self::plain($query)), fn (string $word): bool => $word !== '');

        if ($words === []) {
            return new RegisterResult($this->nothingFound($query), []);
        }

        $shown = $withProducts = $products = [];

        foreach ($register as $entry) {
            $entryText = $entry->name.' '.$entry->place();
            $entryMatches = $this->contains($entryText, $words);

            // When the entry itself matches, only products that match on their own are singled out.
            $found = array_values(array_filter($entry->products, fn (RegisterProduct $product): bool => $this->contains($product->name, $words)
                || (! $entryMatches && $this->contains("{$product->name} {$product->brand} {$entryText}", $words))));

            if ($entryMatches || $found !== []) {
                $shown[] = $entry;
            }

            if ($found !== []) {
                $withProducts[] = $entry;
                array_push($products, ...$found);
            }
        }

        $answer = match (true) {
            count($products) === 1 => $this->oneProduct($products[0], $withProducts[0]),
            $products !== [] => $this->severalProducts(count($products), $withProducts, $query),
            count($shown) === 1 => $this->oneEntry($shown[0]),
            $shown !== [] => $this->holders($shown)." correspondent à «\u{A0}{$query}\u{A0}».",
            default => $this->nothingFound($query),
        };

        return new RegisterResult($answer, $shown, $products);
    }

    /**
     * Whether every word starts a word of the text.
     *
     * @param  array<string>  $words
     */
    private function contains(string $text, array $words): bool
    {
        $text = ' '.self::plain($text);

        return array_all($words, fn (string $word): bool => str_contains($text, ' '.$word));
    }

    /**
     * @param  list<RegisterEntry>  $register
     */
    private function overview(array $register): string
    {
        if ($register === []) {
            return 'Le registre ne compte encore aucun adhérent.';
        }

        $members = count(array_filter($register, fn (RegisterEntry $entry): bool => $entry->isMember));
        $products = array_sum(array_map(fn (RegisterEntry $entry): int => count($entry->products), $register));

        return 'Le registre compte '.$this->count($members, 'adhérent').' et '.($products === 0 ? 'aucun produit' : $this->count($products, 'produit')).'.';
    }

    private function oneProduct(RegisterProduct $product, RegisterEntry $entry): string
    {
        $until = $entry->attestedUntil;
        $derogationEndsFirst = $product->derogationUntil !== null && ($until === null || $product->derogationUntil->lessThan($until));

        $validity = $until === null || $derogationEndsFirst ? '' : ' jusqu’au '.self::date($until);
        $derogation = match (true) {
            ! $product->hasDerogation => '',
            $product->isDerogationPeriodHidden => ', avec une dérogation',
            $derogationEndsFirst => ' avec une dérogation jusqu’au '.self::date($product->derogationUntil),
            $product->derogationUntil === null => ', avec une dérogation permanente',
            default => ', avec une dérogation',
        };

        return "Oui. {$product->name}, de la marque {$product->brand}, figure au registre{$validity}{$derogation}.";
    }

    /**
     * @param  list<RegisterEntry>  $holders
     */
    private function severalProducts(int $count, array $holders, string $query): string
    {
        $members = count(array_filter($holders, fn (RegisterEntry $entry): bool => $entry->isMember));
        $brands = count($holders) - $members;

        $where = implode(' et ', array_filter([
            $members > 0 ? 'chez '.$this->count($members, 'adhérent') : null,
            $brands > 0 ? 'sous '.$brands.($members > 0 ? ' autre' : '').($members > 0 && $brands > 1 ? 's' : '').' marque'.($brands > 1 ? 's' : '') : null,
        ]));

        return "{$count} produits correspondent à «\u{A0}{$query}\u{A0}», {$where}.";
    }

    private function oneEntry(RegisterEntry $entry): string
    {
        $count = count($entry->products);

        if (! $entry->isMember) {
            return "La marque {$entry->name} a ".$this->count($count, 'produit').' au registre, '.($count > 1 ? 'fabriqués' : 'fabriqué').' par un adhérent de l’association.';
        }

        return $entry->name.($entry->town === null ? '' : ', '.$this->inTown($entry->town).',').' est adhérent de l’association. '
            .($count === 0 ? 'Aucun produit enregistré pour le moment.' : $this->count($count, 'produit').($count > 1 ? ' enregistrés.' : ' enregistré.'));
    }

    /**
     * @param  list<RegisterEntry>  $entries
     */
    private function holders(array $entries): string
    {
        $members = count(array_filter($entries, fn (RegisterEntry $entry): bool => $entry->isMember));
        $brands = count($entries) - $members;

        return implode(' et ', array_filter([
            $members > 0 ? $this->count($members, 'adhérent') : null,
            $brands > 0 ? $this->count($brands, 'marque') : null,
        ]));
    }

    private function inTown(string $town): string
    {
        return match (true) {
            str_starts_with(strtolower($town), 'le ') => 'au '.substr($town, 3),
            str_starts_with(strtolower($town), 'les ') => 'aux '.substr($town, 4),
            default => 'à '.$town,
        };
    }

    private function nothingFound(string $query): string
    {
        return "«\u{A0}{$query}\u{A0}» ne figure pas au registre. Vérifiez l’orthographe sur l’emballage, ou cherchez seulement le nom de la marque.";
    }

    private function count(int $count, string $noun): string
    {
        return $count.' '.$noun.($count > 1 ? 's' : '');
    }

    public static function date(CarbonImmutable $date): string
    {
        return $date->settings(['locale' => 'fr'])->isoFormat('Do MMMM YYYY');
    }
}
