<?php

namespace App\Filament\Concerns;

use App\Enums\AttestationStatus;
use App\Enums\MembershipPaymentStatus;
use App\Enums\MembershipStatus;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Models\Attestation;
use App\Models\Membership;
use App\Models\Product;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\MembershipPaymentStatusService;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The « Émettre une attestation » dialog, shared by the company and membership pages and by replacement.
 */
trait IssuesAttestations
{
    use RunsModalServiceActions;

    /**
     * @param  Closure(): ?Membership  $membership
     */
    private function issueAttestationAction(Closure $membership): Action
    {
        return Action::make('issueAttestation')
            ->label('Émettre une attestation')
            ->icon('heroicon-o-document-check')
            ->color('success')
            ->visible(fn (): bool => $this->canIssueFor($membership()))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(fn (): string => $this->issuanceNotice($membership()))
            ->modalSubmitActionLabel("Émettre l'attestation")
            ->schema(fn (): array => [$this->attestedProductsField($membership())])
            ->extraModalFooterActions([$this->previewAttestationAction($membership)])
            ->action(function (array $data, Action $action, AttestationIssuanceService $attestations) use ($membership): void {
                $issued = null;
                $this->runModalServiceAction($action, function (User $user) use ($attestations, $membership, $data, &$issued): void {
                    $issued = $attestations->issue($membership() ?? abort(404), $user, (array) $data['product_ids']);
                }, 'Attestation émise');
                $this->openAttestation($action, $issued);
            });
    }

    /**
     * @param  list<int>|null  $selectedIds  Products ticked at first; all eligible ones by default.
     */
    private function attestedProductsField(?Membership $membership, ?array $selectedIds = null): CheckboxList
    {
        $products = $membership?->company === null
            ? new Collection
            : app(AttestationIssuanceService::class)->eligibleProducts($membership->company);

        return CheckboxList::make('product_ids')
            ->label('Produits éligibles')
            ->helperText($products->isEmpty()
                ? 'Aucun produit éligible : il faut une formule acceptée, des ingrédients toujours couverts et un produit ni suspendu ni retiré.'
                : 'Seuls les produits dont la formule est acceptée et les ingrédients toujours couverts sont proposés.')
            ->options($products->mapWithKeys(fn (Product $product): array => [$product->getKey() => $product->name.' · '.$product->brand])->all())
            ->default($selectedIds === null ? $products->modelKeys() : array_values(array_intersect($products->modelKeys(), $selectedIds)))
            ->bulkToggleable()
            ->required();
    }

    /**
     * @param  Closure(): ?Membership  $membership
     */
    private function previewAttestationAction(Closure $membership): Action
    {
        return Action::make('previewAttestation')
            ->label('Aperçu PDF')
            ->color('gray')
            ->action(function (array $mountedActions, AttestationIssuanceService $attestations) use ($membership): ?StreamedResponse {
                $user = Filament::auth()->user();
                abort_unless($user instanceof User, 403);

                try {
                    $pdf = $attestations->preview($membership() ?? abort(404), $user, (array) ($mountedActions[0]->getRawData()['product_ids'] ?? []));
                } catch (ValidationException $exception) {
                    Notification::make()->title(Arr::flatten($exception->errors())[0] ?? 'Aperçu impossible.')->danger()->send();

                    return null;
                }

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf;
                }, 'apercu-attestation.pdf', ['Content-Type' => 'application/pdf']);
            });
    }

    private function canIssueFor(?Membership $membership): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && $user->can('issue', Attestation::class)
            && $this->canBeAttested($membership)
            && ! $membership?->attestations()->where('status', AttestationStatus::Issued)->exists();
    }

    private function canBeAttested(?Membership $membership): bool
    {
        return $membership?->currentStatus() === MembershipStatus::Active && $membership->company?->trashed() === false;
    }

    private function issuanceNotice(?Membership $membership): string
    {
        return $this->unpaidWarning($membership)."L'attestation ne pourra plus être modifiée, seulement remplacée ou révoquée.";
    }

    private function unpaidWarning(?Membership $membership): string
    {
        return $membership !== null && app(MembershipPaymentStatusService::class)->status($membership) !== MembershipPaymentStatus::Paid
            ? "Attention : l'adhésion n'est pas entièrement réglée. "
            : '';
    }

    private function openAttestation(Action $action, ?Attestation $attestation): void
    {
        if ($attestation !== null) {
            $action->redirect(AttestationResource::getUrl('view', ['record' => $attestation]));
        }
    }
}
