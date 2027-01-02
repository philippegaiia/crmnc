<?php

namespace App\Services;

use App\Enums\AttestationStatus;
use App\Enums\DerogationStatus;
use App\Enums\ProductCommercialStatus;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Membership;
use App\Services\PublicRegister\RegisterEntry;
use App\Services\PublicRegister\RegisterProduct;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The only place that decides what the public may see. It never returns models, only the public fields.
 */
class PublicRegisterService
{
    /**
     * @return list<RegisterEntry>
     */
    public function entries(): array
    {
        $memberships = $this->memberships();
        $derogations = $this->activeDerogations($memberships);
        $entries = [];
        $brands = [];

        foreach ($memberships as $membership) {
            /** @var Company $company */
            $company = $membership->company;
            $attestation = $membership->attestations->first();
            $lines = $attestation->products ?? [];
            $whiteLabelBrands = $this->whiteLabelBrands($lines);
            $products = [];

            foreach ($lines as $line) {
                $product = $this->registeredProduct($line, $derogations);

                if ($product === null) {
                    continue;
                }

                $brand = PublicRegisterSearch::plain($product->brand);

                if (in_array($brand, $whiteLabelBrands, true)) {
                    $brands[$brand][] = $product->withoutDerogationPeriod();
                } else {
                    $products[] = $product;
                }
            }

            $entries[] = new RegisterEntry(
                name: $this->companyName($company),
                isMember: true,
                products: $this->sortedByName($products),
                town: $this->town($company),
                area: $this->area($company),
                website: $this->website($company),
                attestedUntil: $products === [] ? null : $attestation?->valid_until->toImmutable(),
            );
        }

        foreach ($brands as $products) {
            // No attestation date, like no derogation period: the same one on the maker's own entry would reveal who makes the product.
            $entries[] = new RegisterEntry(name: $products[0]->brand, isMember: false, products: $this->sortedByName($products));
        }

        return $this->sortedByName($entries);
    }

    /**
     * Current memberships of listed companies, with their attestation in force.
     *
     * @return Collection<int, Membership>
     */
    private function memberships(): Collection
    {
        $today = ParisCalendar::today();

        return Membership::query()
            ->coveringToday()
            ->whereIn('company_id', Company::query()->where('is_listed_publicly', true)->select('id'))
            ->with([
                'company.country',
                'attestations' => fn (HasMany $query) => $query
                    ->where('status', AttestationStatus::Issued)
                    ->whereDate('valid_from', '<=', $today)
                    ->whereDate('valid_until', '>=', $today)
                    ->with('products.product'),
            ])
            ->get();
    }

    /**
     * @param  Collection<int, Membership>  $memberships
     * @return list<int>
     */
    private function activeDerogations(Collection $memberships): array
    {
        $ids = $memberships
            ->flatMap(fn (Membership $membership) => $membership->attestations)
            ->flatMap(fn (Attestation $attestation) => $attestation->products)
            ->flatMap(fn (AttestationProduct $line): array => array_column($line->snapshot['derogations'], 'id'))
            ->unique();

        $active = Derogation::query()->whereKey($ids->all())->get()
            ->filter(fn (Derogation $derogation): bool => $derogation->status() === DerogationStatus::Active);

        return array_values($active->modelKeys());
    }

    /**
     * The product as the attestation describes it, or null when it is no longer covered.
     *
     * @param  list<int>  $activeDerogations
     */
    private function registeredProduct(AttestationProduct $line, array $activeDerogations): ?RegisterProduct
    {
        if (in_array($line->product?->commercial_status, [null, ProductCommercialStatus::Suspendu, ProductCommercialStatus::Retire], true)) {
            return null;
        }

        $derogations = $line->snapshot['derogations'];

        foreach ($derogations as $derogation) {
            if (! in_array($derogation['id'], $activeDerogations, true)) {
                return null;
            }
        }

        $endDates = array_filter(array_column($derogations, 'expires_at'));

        return new RegisterProduct(
            name: $line->snapshot['name'],
            brand: $line->snapshot['brand'],
            hasDerogation: $derogations !== [],
            derogationUntil: $endDates === [] ? null : CarbonImmutable::parse(min($endDates)),
        );
    }

    /**
     * Brands this company makes for a client. One product with a client is enough for the whole brand, whether the client
     * was recorded before or after the attestation: a forgotten field must not reveal the maker.
     *
     * @param  iterable<AttestationProduct>  $lines
     * @return list<string>
     */
    private function whiteLabelBrands(iterable $lines): array
    {
        $brands = [];

        foreach ($lines as $line) {
            if (filled($line->snapshot['white_label_client']) || filled($line->product?->white_label_client)) {
                $brands[] = PublicRegisterSearch::plain($line->snapshot['brand']);
            }
        }

        return $brands;
    }

    private function companyName(Company $company): string
    {
        return filled($company->usual_name) ? $company->usual_name : $company->legal_name;
    }

    private function town(Company $company): ?string
    {
        return filled($company->city) ? trim($company->city) : null;
    }

    /**
     * The département in France, otherwise the country. Left out when it only repeats the town (Paris).
     */
    private function area(Company $company): ?string
    {
        $area = $company->country_code === 'FR'
            ? $this->department((string) $company->postal_code)
            : $company->country?->name_fr;

        return $area === null || PublicRegisterSearch::plain($area) === PublicRegisterSearch::plain((string) $company->city) ? null : $area;
    }

    private function department(string $postcode): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $postcode);

        if (strlen($digits) !== 5) {
            return null;
        }

        $prefix = match (true) {
            str_starts_with($digits, '20') => $digits < '20200' ? '2A' : '2B',
            str_starts_with($digits, '97'), str_starts_with($digits, '98') => substr($digits, 0, 3),
            default => substr($digits, 0, 2),
        };

        return config("departments.{$prefix}");
    }

    /**
     * Only plain web addresses: no javascript: link, and no user name that disguises the real site.
     */
    private function website(Company $company): ?string
    {
        $url = trim((string) $company->website);
        $parts = filter_var($url, FILTER_VALIDATE_URL) === false ? false : parse_url($url);

        if ($parts === false || isset($parts['user']) || blank($parts['host'] ?? null)) {
            return null;
        }

        return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ? $url : null;
    }

    /**
     * Alphabetical order without accents, capitals or the article in front.
     *
     * @template T of RegisterEntry|RegisterProduct
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    private function sortedByName(array $items): array
    {
        $key = fn (RegisterEntry|RegisterProduct $item): string => (string) preg_replace('/^(le|la|les|l) /', '', PublicRegisterSearch::plain($item->name));

        usort($items, fn (RegisterEntry|RegisterProduct $a, RegisterEntry|RegisterProduct $b): int => $key($a) <=> $key($b));

        return $items;
    }
}
