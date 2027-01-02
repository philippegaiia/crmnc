<?php

namespace App\Services;

use App\Enums\AttestationStatus;
use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentControlStatus;
use App\Enums\DocumentType;
use App\Enums\FormulaVersionStatus;
use App\Enums\MembershipStatus;
use App\Enums\ProductCommercialStatus;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\FormulaLine;
use App\Models\Membership;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Issues, replaces and revokes attestations. Everything printed is copied at that moment and never changes afterwards.
 */
class AttestationIssuanceService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ProductReadinessService $productReadiness,
        private readonly LabIngredientStatusService $ingredientStatus,
        private readonly DerogationCoverageService $derogations,
        private readonly AttestationPdfRenderer $renderer,
        private readonly FollowUpNotifier $notifier,
    ) {}

    /**
     * @return Collection<int, Product>
     */
    public function eligibleProducts(Company $company): Collection
    {
        return $this->eligibleProductsOf([$company->getKey()]);
    }

    /**
     * The same for several companies, in a fixed number of queries.
     *
     * @param  array<int|string>  $companyIds
     * @return Collection<int, Product>
     */
    public function eligibleProductsOf(array $companyIds): Collection
    {
        return Product::query()
            ->whereIn('company_id', $companyIds)
            ->whereNotIn('commercial_status', [ProductCommercialStatus::Suspendu, ProductCommercialStatus::Retire])
            ->whereHas('currentFormulaVersion', fn (Builder $query): Builder => $query->where('workflow_status', FormulaVersionStatus::Accepte))
            ->with([
                'category',
                'currentFormulaVersion.formula',
                'currentFormulaVersion.evaluation',
                'currentFormulaVersion.lines.labIngredient.latestReview',
                'currentFormulaVersion.lines.labIngredient.documents',
                'currentFormulaVersion.lines.labIngredient.derogations',
            ])
            ->orderBy('name')
            ->get()
            ->filter(fn (Product $product): bool => $this->productReadiness->isEligible($product))
            ->values();
    }

    /**
     * @param  array<int|string>  $productIds
     */
    public function issue(Membership $membership, User $actor, array $productIds): Attestation
    {
        Gate::forUser($actor)->authorize('issue', Attestation::class);

        return $this->storing(function (string $filePath) use ($membership, $actor, $productIds): Attestation {
            $fresh = $this->lockMembership($membership->getKey());
            $current = Attestation::query()->where('membership_id', $fresh->getKey())->where('status', AttestationStatus::Issued)->first();

            if ($current !== null) {
                throw ValidationException::withMessages([
                    'attestation' => "L'attestation {$current->number} est déjà émise pour cette adhésion ; remplacez-la ou révoquez-la.",
                ]);
            }

            return $this->create($fresh, $actor, $productIds, $filePath);
        });
    }

    /**
     * @param  array<int|string>  $productIds
     */
    public function replace(Attestation $attestation, User $actor, array $productIds, string $reason): Attestation
    {
        Gate::forUser($actor)->authorize('replace', $attestation);
        $reason = $this->requiredReason('replacement_reason', $reason);

        return $this->storing(function (string $filePath) use ($attestation, $actor, $productIds, $reason): Attestation {
            $membership = $this->lockMembership($attestation->membership_id);
            $this->close($attestation, ['status' => AttestationStatus::Replaced]);

            return $this->create($membership, $actor, $productIds, $filePath, [
                'replaces_id' => $attestation->getKey(),
                'replacement_reason' => $reason,
            ]);
        });
    }

    public function revoke(Attestation $attestation, User $actor, string $reason): Attestation
    {
        Gate::forUser($actor)->authorize('revoke', $attestation);

        $this->close($attestation, [
            'status' => AttestationStatus::Revoked,
            'revoked_at' => now(),
            'revoked_by' => $actor->getKey(),
            'revocation_reason' => $this->requiredReason('revocation_reason', $reason),
        ]);

        $attestation->refresh();
        $this->notifier->attestationChanged($attestation, $actor);

        return $attestation;
    }

    /**
     * The same PDF marked « APERÇU », without a number and never stored.
     *
     * @param  array<int|string>  $productIds
     */
    public function preview(Membership $membership, User $actor, array $productIds): string
    {
        Gate::forUser($actor)->authorize('issue', Attestation::class);

        [$attestation, $lines] = $this->draft($membership, $actor, $productIds);

        return $this->renderer->pdf($attestation->setRelation('products', $lines), isPreview: true);
    }

    /**
     * @param  array<int|string>  $productIds
     * @param  array<string, mixed>  $replacement
     */
    private function create(Membership $membership, User $actor, array $productIds, string $filePath, array $replacement = []): Attestation
    {
        [$attestation, $lines] = $this->draft($membership, $actor, $productIds);
        $year = (int) $attestation->issued_at->setTimezone(ParisCalendar::timezone())->format('Y');
        $sequence = (int) Attestation::query()->where('year', $year)->max('sequence') + 1;

        $attestation->fill([
            'number' => sprintf('NC-%d-%04d', $year, $sequence),
            'year' => $year,
            'sequence' => $sequence,
            ...$replacement,
        ])->save();
        $attestation->products()->saveMany($lines);
        $attestation->setRelation('products', $lines);

        if (! Storage::disk('local')->put($filePath, $this->renderer->pdf($attestation))) {
            throw new RuntimeException('The attestation PDF could not be stored.');
        }

        $attestation->document()->create([
            'type' => DocumentType::Attestation,
            'file_path' => $filePath,
            'original_name' => $attestation->number.'.pdf',
            'received_date' => ParisCalendar::today(),
            'issuer' => $attestation->snapshot['association']['name'],
            'valid_from' => $attestation->valid_from,
            'valid_until' => $attestation->valid_until,
            'control_status' => DocumentControlStatus::Validated,
            'verified_by' => $actor->getKey(),
            'verified_at' => now(),
            'access_level' => DocumentAccessLevel::Adherent,
        ]);
        $this->notifier->attestationChanged($attestation, $actor);

        return $attestation;
    }

    /**
     * Check every condition and copy what the attestation will say, without saving anything.
     *
     * @param  array<int|string>  $productIds
     * @return array{Attestation, Collection<int, AttestationProduct>}
     */
    private function draft(Membership $membership, User $actor, array $productIds): array
    {
        if ($membership->currentStatus() !== MembershipStatus::Active || $membership->company === null) {
            throw ValidationException::withMessages(['membership' => "L'adhésion doit être active aujourd'hui."]);
        }

        if ($membership->company->trashed()) {
            throw ValidationException::withMessages(['company' => 'Cette société a été supprimée.']);
        }

        $association = $this->settings->association();

        if ($association['address'] === null || $association['signatory_name'] === null || $association['signatory_role'] === null) {
            throw ValidationException::withMessages([
                'association' => "Complétez d'abord l'adresse de l'association et le signataire dans Paramètres.",
            ]);
        }

        $products = $this->chosenProducts($membership->company, $productIds);
        $attestation = new Attestation([
            'company_id' => $membership->company_id,
            'membership_id' => $membership->getKey(),
            'status' => AttestationStatus::Issued,
            'issued_at' => now(),
            'issued_by' => $actor->getKey(),
            'valid_from' => ParisCalendar::today(),
            'valid_until' => $membership->ends_on,
            'template_version' => AttestationPdfRenderer::TEMPLATE_VERSION,
            'snapshot' => [
                'company' => ['legal_name' => $membership->company->legal_name, 'address' => $membership->company->addressLines()],
                'association' => $association,
            ],
        ]);

        return [$attestation, new Collection($products->map(fn (Product $product): AttestationProduct => new AttestationProduct([
            'product_id' => $product->getKey(),
            'snapshot' => $this->productSnapshot($product),
        ]))->all())];
    }

    /**
     * @param  array<int|string>  $productIds
     * @return Collection<int, Product>
     */
    private function chosenProducts(Company $company, array $productIds): Collection
    {
        $ids = array_values(array_unique(array_map(intval(...), $productIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['product_ids' => 'Choisissez au moins un produit.']);
        }

        $products = $this->eligibleProducts($company)->whereIn('id', $ids)->values();

        if ($products->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'product_ids' => "Un des produits choisis n'est plus éligible. Fermez cette fenêtre puis recommencez.",
            ]);
        }

        return $products;
    }

    /**
     * @return array<string, mixed>
     */
    private function productSnapshot(Product $product): array
    {
        $version = $product->currentFormulaVersion ?? throw new RuntimeException('An eligible product has a formula version.');

        return [
            'name' => $product->name,
            'brand' => $product->brand,
            'white_label_client' => $product->white_label_client,
            'category' => $product->category?->name,
            'formula_version_id' => $version->getKey(),
            'formula_code' => $version->formula?->internal_code,
            'formula_version' => $version->version_number,
            'decision' => $version->workflow_status->value,
            'decided_on' => $version->evaluation?->decided_at?->setTimezone(ParisCalendar::timezone())->toDateString(),
            'derogations' => $version->lines
                ->reject(fn (FormulaLine $line): bool => $line->labIngredient !== null && $this->ingredientStatus->hasValidApproval($line->labIngredient))
                ->map(fn (FormulaLine $line): ?Derogation => $this->derogations->longestCoveringDerogation($line, $product))
                ->filter()
                ->unique('id')
                ->map(fn (Derogation $derogation): array => [
                    'id' => $derogation->getKey(),
                    'ingredient' => $derogation->labIngredient?->commercial_name,
                    'scope' => $derogation->scope->value,
                    'reason' => $derogation->reason,
                    'conditions' => $derogation->conditions,
                    'expires_at' => $derogation->is_permanent ? null : $derogation->expires_at?->toDateString(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Run everything in one transaction, retried if the database is busy; if it fails, the PDF is removed with the rows.
     *
     * @param  \Closure(string): Attestation  $callback
     */
    private function storing(\Closure $callback): Attestation
    {
        $filePath = 'documents/'.ParisCalendar::today()->format('Y/m').'/'.Str::uuid().'.pdf';

        try {
            return DB::transaction(fn (): Attestation => $callback($filePath), attempts: 3);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($filePath);

            if ($exception instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'attestation' => 'Une autre attestation vient d’être émise en même temps. Recommencez.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function close(Attestation $attestation, array $changes): void
    {
        $updatedRows = Attestation::query()
            ->whereKey($attestation->getKey())
            ->where('status', AttestationStatus::Issued)
            ->update([...$changes, 'updated_at' => now()]);

        if ($updatedRows === 0) {
            throw ValidationException::withMessages(['attestation' => "Cette attestation n'est plus en vigueur."]);
        }
    }

    private function requiredReason(string $field, string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 5000) {
            throw ValidationException::withMessages([$field => 'Un motif est obligatoire (5000 caractères maximum).']);
        }

        return $reason;
    }

    private function lockMembership(int $membershipId): Membership
    {
        return Membership::query()->whereKey($membershipId)->lockForUpdate()->firstOrFail();
    }
}
