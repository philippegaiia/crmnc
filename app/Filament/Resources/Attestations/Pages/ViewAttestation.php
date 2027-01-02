<?php

namespace App\Filament\Resources\Attestations\Pages;

use App\Enums\AttestationStatus;
use App\Filament\Concerns\IssuesAttestations;
use App\Filament\Concerns\RunsServiceActions;
use App\Filament\Resources\Attestations\AttestationResource;
use App\Filament\Resources\Attestations\Tables\AttestationsTable;
use App\Models\Attestation;
use App\Models\AttestationProduct;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;

class ViewAttestation extends ViewRecord
{
    use IssuesAttestations;
    use RunsServiceActions;

    protected static string $resource = AttestationResource::class;

    public function getTitle(): string
    {
        return $this->attestation()->number;
    }

    protected function getHeaderActions(): array
    {
        return [
            AttestationsTable::downloadAction(),
            ActionGroup::make([
                Action::make('replaceAttestation')
                    ->label('Remplacer')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => $this->isInForce()
                        && $this->userCan('replace', $this->attestation())
                        && $this->canBeAttested($this->attestation()->membership))
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalDescription(fn (): string => $this->missingSettingsNotice() ?? $this->unpaidWarning($this->attestation()->membership).$this->droppedProductsWarning().$this->missingProductsNotice()."Une nouvelle attestation sera émise avec les données actuelles et un nouveau numéro. L'adhérent ne pourra plus télécharger {$this->attestation()->number}.")
                    ->modalSubmitActionLabel("Remplacer l'attestation")
                    ->modalSubmitAction($this->submitWhenPrintable(...))
                    ->schema(fn (): array => ! $this->canPrintAttestations() ? [] : [
                        $this->attestedProductsField(
                            $this->attestation()->membership,
                            array_values($this->attestation()->products->map(fn (AttestationProduct $line): int => $line->product_id)->all()),
                        ),
                        Textarea::make('replacement_reason')->label('Motif')->helperText("L'adhérent verra ce motif.")->required()->maxLength(5000)->rows(3),
                    ])
                    ->extraModalFooterActions([$this->previewAttestationAction(fn () => $this->attestation()->membership), $this->openSettingsAction()])
                    ->action(function (array $data, Action $action, AttestationIssuanceService $attestations): void {
                        $issued = null;
                        $this->runModalServiceAction($action, function (User $user) use ($attestations, $data, &$issued): void {
                            $issued = $attestations->replace($this->attestation(), $user, (array) ($data['product_ids'] ?? []), (string) ($data['replacement_reason'] ?? ''));
                        }, 'Attestation remplacée');
                        $this->openAttestation($action, $issued);
                    }),
                Action::make('revokeAttestation')
                    ->label('Révoquer')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => $this->isInForce() && $this->userCan('revoke', $this->attestation()))
                    ->modalDescription("Cette action est définitive. L'adhérent ne pourra plus télécharger l'attestation, mais un exemplaire déjà téléchargé reste en circulation.")
                    ->modalSubmitActionLabel("Révoquer l'attestation")
                    ->schema([
                        Textarea::make('revocation_reason')->label('Motif')->helperText("L'adhérent verra ce motif.")->required()->maxLength(5000)->rows(3),
                    ])
                    ->action(fn (array $data, Action $action, AttestationIssuanceService $attestations) => $this->runServiceAction(
                        $action,
                        fn (User $user): Attestation => $attestations->revoke($this->attestation(), $user, (string) $data['revocation_reason']),
                        'Attestation révoquée',
                    )),
            ])
                ->label('Autres actions')
                ->button()
                ->color('gray')
                ->dropdownWidth(Width::ExtraSmall),
        ];
    }

    private function droppedProductsWarning(): string
    {
        $company = $this->attestation()->membership?->company;
        $eligibleIds = $company === null ? [] : app(AttestationIssuanceService::class)->eligibleProducts($company)->modelKeys();
        $dropped = $this->attestation()->products->reject(fn (AttestationProduct $line): bool => in_array($line->product_id, $eligibleIds, true));

        return $dropped->isEmpty() ? '' : "Ces produits ne sont plus éligibles et n'y figureront plus : "
            .$dropped->map(fn (AttestationProduct $line): string => $line->snapshot['name'])->implode(', ').'. ';
    }

    private function missingProductsNotice(): string
    {
        $company = $this->attestation()->membership?->company;
        $missing = $company === null
            ? collect()
            : app(AttestationIssuanceService::class)->eligibleProducts($company)->whereNotIn('id', $this->attestation()->products->pluck('product_id'));

        return $missing->isEmpty() ? '' : "Produits acceptés qui n'y figurent pas encore, à cocher pour les ajouter : ".$missing->implode('name', ', ').'. ';
    }

    private function isInForce(): bool
    {
        return $this->attestation()->status === AttestationStatus::Issued;
    }

    private function attestation(): Attestation
    {
        $record = $this->getRecord();

        if (! $record instanceof Attestation) {
            abort(404);
        }

        return $record;
    }
}
