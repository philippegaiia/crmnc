<?php

namespace App\Services;

use App\Enums\AttestationStatus;
use App\Enums\FormulaVersionStatus;
use App\Enums\LabIngredientStatus;
use App\Enums\MembershipStatus;
use App\Enums\ProductCommercialStatus;
use App\Filament\Resources\FormulaVersions\FormulaVersionResource;
use App\Filament\Resources\LabIngredients\LabIngredientResource;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Number;

/**
 * What a member sees on arriving: where their membership and products stand, and what is expected from them.
 *
 * @phpstan-type Todo array{label: string, url: string}
 * @phpstan-type ProductLine array{name: string, status: string, color: string, url: string}
 */
class MemberDashboardService
{
    public function __construct(
        private readonly FollowUpService $followUp,
        private readonly FormulaReadinessService $formulaReadiness,
        private readonly ProductReadinessService $productReadiness,
        private readonly LabIngredientStatusService $ingredientStatus,
        private readonly MembershipPaymentStatusService $payments,
    ) {}

    /**
     * @return array{membership: Membership|null, attestation: Attestation|null, todo: list<Todo>, products: list<ProductLine>}
     */
    public function for(Company $company): array
    {
        $attestation = $this->currentAttestation($company);
        $products = $this->products($company);
        $formulas = $this->formulas($company);

        return [
            'membership' => $this->membership($company),
            'attestation' => $attestation,
            'todo' => [
                ...$this->ingredientsToFix($company, $products, $formulas),
                ...$this->formulasToFinish($formulas),
                ...$this->productsToUpdate($products),
                ...$this->membershipsToSettle($company),
            ],
            'products' => array_values($products->map(fn (Product $product): array => $this->productLine($product, $attestation))->all()),
        ];
    }

    /**
     * The membership in force, otherwise the next one, otherwise the last one.
     */
    private function membership(Company $company): ?Membership
    {
        $order = [MembershipStatus::Active, MembershipStatus::Upcoming, MembershipStatus::Pending];

        return $company->memberships()->orderByDesc('starts_on')->get()
            ->sortBy(fn (Membership $membership): int => ($position = array_search($membership->currentStatus(), $order, true)) === false ? count($order) : $position)
            ->first();
    }

    private function currentAttestation(Company $company): ?Attestation
    {
        return $company->attestations()
            ->where('status', AttestationStatus::Issued)
            ->whereIn('membership_id', $company->memberships()->coveringToday()->select('id'))
            ->whereDate('valid_until', '>=', ParisCalendar::today())
            ->with('products')
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, Product>
     */
    private function products(Company $company): Collection
    {
        return $company->products()
            ->where('commercial_status', '!=', ProductCommercialStatus::Retire)
            ->with([
                'currentFormulaVersion.formula.versions',
                'currentFormulaVersion.evaluation',
                'currentFormulaVersion.lines.ingredient',
                'currentFormulaVersion.lines.labIngredient.latestReview',
                'currentFormulaVersion.lines.labIngredient.documents',
                'currentFormulaVersion.lines.labIngredient.derogations',
            ])
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Formula>
     */
    private function formulas(Company $company): Collection
    {
        return $company->formulas()
            ->where('is_active', true)
            ->with([
                'versions.lines.ingredient',
                'versions.lines.labIngredient.latestReview',
                'versions.lines.labIngredient.documents',
                'versions.lines.labIngredient.derogations',
            ])
            ->orderBy('internal_code')
            ->get();
    }

    /**
     * The link opens the page where the member can act, or the record when the committee left a comment to read first.
     * Requests for information come first. Other problems only count where the ingredient is used without being covered.
     *
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, Formula>  $formulas
     * @return list<Todo>
     */
    private function ingredientsToFix(Company $company, Collection $products, Collection $formulas): array
    {
        $inProgress = $formulas->flatMap(fn (Formula $formula) => $formula->versions->filter(fn (FormulaVersion $version): bool => in_array($version->workflow_status, [
            FormulaVersionStatus::Brouillon,
            FormulaVersionStatus::Soumis,
            FormulaVersionStatus::Incomplet,
            FormulaVersionStatus::EnEtude,
            FormulaVersionStatus::AttenteInfo,
        ], true)));
        $usedLines = $inProgress->flatMap(fn (FormulaVersion $version) => $version->lines)->map(fn (FormulaLine $line): array => [$line, null])
            ->concat($products
                ->reject(fn (Product $product): bool => $product->commercial_status === ProductCommercialStatus::Suspendu)
                ->flatMap(fn (Product $product) => collect($product->currentFormulaVersion?->lines)->map(fn (FormulaLine $line): array => [$line, $product])));
        $used = [];
        $uncovered = [];

        foreach ($usedLines as [$line, $product]) {
            if ($line->labIngredient === null) {
                continue;
            }

            $used[] = $line->lab_ingredient_id;

            if (! $this->formulaReadiness->isIngredientCovered($line, $product)) {
                $uncovered[] = $line->lab_ingredient_id;
            }
        }

        $expiring = $this->followUp->expiringIngredients(LabIngredient::query())->whereKey($used)->pluck('id')->all();

        return array_values($company->labIngredients()
            ->with(['latestReview', 'documents', 'expiringDocuments'])
            ->orderBy('commercial_name')
            ->get()
            ->map(function (LabIngredient $ingredient) use ($uncovered, $expiring): ?array {
                $status = $this->ingredientStatus->status($ingredient);
                $name = $ingredient->commercial_name;
                $label = match (true) {
                    $status === LabIngredientStatus::InformationRequested => "Compléter : {$name} (informations demandées)",
                    in_array($ingredient->getKey(), $uncovered, true) => match (true) {
                        $status === LabIngredientStatus::Refused => "Remplacer ou soumettre de nouveau : {$name} (refusé)",
                        $status === LabIngredientStatus::Expired => "Soumettre de nouveau : {$name} (approbation expirée)",
                        $this->ingredientStatus->hasChangedSinceApproval($ingredient) => "Soumettre de nouveau : {$name} (modifié depuis l'approbation)",
                        $status === LabIngredientStatus::NotSubmitted => "Soumettre : {$name} (pas encore soumis)",
                        default => null,
                    },
                    $status === LabIngredientStatus::Approved && in_array($ingredient->getKey(), $expiring, true) => $this->expiryLabel($ingredient),
                    default => null,
                };

                return $label === null ? null : [
                    'rank' => $status === LabIngredientStatus::InformationRequested ? 0 : 1,
                    'label' => $label,
                    'url' => LabIngredientResource::getUrl(
                        in_array($status, [LabIngredientStatus::InformationRequested, LabIngredientStatus::Refused], true) ? 'view' : 'edit',
                        ['record' => $ingredient],
                        panel: 'portal',
                    ),
                ];
            })
            ->filter()
            ->sortBy('rank')
            ->map(fn (array $item): array => ['label' => $item['label'], 'url' => $item['url']])
            ->all());
    }

    private function expiryLabel(LabIngredient $ingredient): string
    {
        $approvedUntil = $ingredient->latestReview?->valid_until;
        $deadline = $ingredient->nextDeadline();

        if ($approvedUntil !== null && $deadline !== null && $approvedUntil->equalTo($deadline)) {
            return "Renouveler les documents : {$ingredient->commercial_name} (approuvé jusqu'au {$deadline->format('d/m/Y')})";
        }

        return "Renouveler les documents : {$ingredient->commercial_name} (un document se termine le {$deadline?->format('d/m/Y')})";
    }

    /**
     * Drafts to finish or submit, files the committee sent back unless a newer version was submitted since, and refused
     * formulas that were not corrected. A draft that only waits for the committee to approve ingredients is not listed.
     *
     * @param  Collection<int, Formula>  $formulas
     * @return list<Todo>
     */
    private function formulasToFinish(Collection $formulas): array
    {
        $todo = [];

        foreach ($formulas as $formula) {
            $versions = $formula->versions->sortByDesc('version_number');
            $lastSubmitted = $versions->first(fn (FormulaVersion $version): bool => $version->isSubmitted());
            $latest = $versions->first();
            $label = fn (FormulaVersion $version): string => "{$formula->internal_code}, version {$version->version_number}";

            if ($latest !== null && ! $latest->isSubmitted()) {
                $readiness = $this->formulaReadiness->assess($latest);
                $isUnfinished = collect($readiness['checks'])->contains(fn (array $check): bool => ! $check['passed'] && $check['key'] !== 'ingredients_approved');

                if ($readiness['is_ready'] || $isUnfinished) {
                    $todo[] = [
                        'label' => $isUnfinished ? "Terminer : {$label($latest)} (formule incomplète)" : "Soumettre : {$label($latest)} (prête)",
                        'url' => $this->versionUrl($latest, 'edit'),
                    ];
                }
            }

            if ($latest?->workflow_status === FormulaVersionStatus::Refuse) {
                $todo[] = ['label' => "Corriger : {$label($latest)} (formule refusée)", 'url' => $this->versionUrl($latest)];
            }

            $reason = match ($lastSubmitted?->workflow_status) {
                FormulaVersionStatus::Incomplet => 'dossier incomplet',
                FormulaVersionStatus::AttenteInfo => 'informations demandées',
                default => null,
            };

            if ($lastSubmitted !== null && $reason !== null) {
                $todo[] = ['label' => "Compléter : {$label($lastSubmitted)} ({$reason})", 'url' => $this->versionUrl($lastSubmitted)];
            }
        }

        return $todo;
    }

    /**
     * Products without a formula, or still on an older version than the accepted one: they cannot be on an attestation.
     *
     * @param  Collection<int, Product>  $products
     * @return list<Todo>
     */
    private function productsToUpdate(Collection $products): array
    {
        $todo = [];

        foreach ($products as $product) {
            if ($product->commercial_status === ProductCommercialStatus::Suspendu) {
                continue;
            }

            $url = ProductResource::getUrl('edit', ['record' => $product], panel: 'portal');
            $current = $product->currentFormulaVersion;

            if ($current === null) {
                $todo[] = ['label' => "Choisir une formule : {$product->name}", 'url' => $url];

                continue;
            }

            $accepted = $current->formula?->versions->first(fn (FormulaVersion $version): bool => $version->workflow_status === FormulaVersionStatus::Accepte
                && $version->version_number > $current->version_number);

            if ($accepted !== null) {
                $todo[] = ['label' => "Choisir la version acceptée : {$product->name} ({$current->formula->internal_code}, version {$accepted->version_number})", 'url' => $url];
            }
        }

        return $todo;
    }

    /**
     * @return list<Todo>
     */
    private function membershipsToSettle(Company $company): array
    {
        $mine = fn (): Builder => Membership::query()->where('company_id', $company->getKey())->orderBy('starts_on');
        $url = fn (Membership $membership): string => MembershipResource::getUrl('view', ['record' => $membership], panel: 'portal');
        $todo = [];

        foreach ($this->followUp->renewals($mine())->get() as $membership) {
            $isOver = $membership->currentStatus() === MembershipStatus::Expired;
            $todo[] = [
                'label' => "Renouveler l'adhésion, ".($isOver ? 'terminée' : 'qui se termine')." le {$membership->ends_on->format('d/m/Y')}",
                'url' => $url($membership),
            ];
        }

        foreach ($this->followUp->unpaidMemberships($mine())->get() as $membership) {
            $todo[] = [
                'label' => 'Régler le solde : '.$this->euros($this->payments->remainingCents($membership)),
                'url' => $url($membership),
            ];
        }

        return $todo;
    }

    private function euros(int $cents): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', (string) Number::currency($cents / 100, 'EUR', 'fr'));
    }

    /**
     * @return ProductLine
     */
    private function productLine(Product $product, ?Attestation $attestation): array
    {
        [$status, $color] = $this->productStatus($product, $attestation);

        return [
            'name' => $product->name,
            'status' => $status,
            'color' => $color,
            'url' => ProductResource::getUrl('view', ['record' => $product], panel: 'portal'),
        ];
    }

    /**
     * @return array{string, string}
     */
    private function productStatus(Product $product, ?Attestation $attestation): array
    {
        $version = $product->currentFormulaVersion;

        if ($product->commercial_status === ProductCommercialStatus::Suspendu) {
            return ['Suspendu', 'gray'];
        }

        if ($version === null) {
            return ['Aucune formule choisie', 'gray'];
        }

        if (! $version->isSubmitted()) {
            return $this->formulaReadiness->assess($version)['is_ready'] ? ['Formule prête à soumettre', 'info'] : ['Brouillon', 'gray'];
        }

        return match ($version->workflow_status) {
            FormulaVersionStatus::Brouillon, FormulaVersionStatus::Soumis => ['Soumis, dossier en cours de contrôle', 'info'],
            FormulaVersionStatus::Incomplet => ['Dossier incomplet', 'danger'],
            FormulaVersionStatus::EnEtude => $this->studyStatus($version),
            FormulaVersionStatus::AttenteInfo => ['En attente de vos informations', 'warning'],
            FormulaVersionStatus::Accepte => match (true) {
                ! $this->productReadiness->isEligible($product) => ["Accepté, mais un ingrédient n'est plus valide", 'warning'],
                $this->isListedOn($attestation, $product, $version) => ["Accepté, sur l'attestation", 'success'],
                default => ["Accepté, pas encore sur l'attestation", 'success'],
            },
            FormulaVersionStatus::Refuse => ['Formule refusée', 'danger'],
            FormulaVersionStatus::Remplace => ['Version remplacée', 'gray'],
        };
    }

    /**
     * @return array{string, string}
     */
    private function studyStatus(FormulaVersion $version): array
    {
        $due = $version->evaluation?->due_at;

        if ($due === null) {
            return ['En étude', 'info'];
        }

        $day = $due->copy()->timezone(ParisCalendar::timezone())->format('d/m/Y');

        return $due->isPast()
            ? ["En étude, réponse en retard (prévue avant le {$day})", 'warning']
            : ["En étude, réponse prévue avant le {$day}", 'info'];
    }

    /**
     * Whether the attestation lists this product with its current formula version.
     */
    private function isListedOn(?Attestation $attestation, Product $product, FormulaVersion $version): bool
    {
        return $attestation !== null && $attestation->products->contains(
            fn (AttestationProduct $line): bool => $line->product_id === $product->getKey()
                && (isset($line->snapshot['formula_version_id'])
                    ? $line->snapshot['formula_version_id'] === $version->getKey()
                    : $line->snapshot['formula_code'] === $version->formula?->internal_code && $line->snapshot['formula_version'] === $version->version_number),
        );
    }

    private function versionUrl(FormulaVersion $version, string $page = 'view'): string
    {
        return FormulaVersionResource::getUrl($page, ['record' => $version], panel: 'portal');
    }
}
