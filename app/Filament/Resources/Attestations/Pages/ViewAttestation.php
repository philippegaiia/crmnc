<?php

namespace App\Filament\Resources\Attestations\Pages;

use App\Enums\AttestationStatus;
use App\Enums\MembershipStatus;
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
                        && $this->attestation()->membership?->currentStatus() === MembershipStatus::Active)
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalDescription(fn (): string => "Une nouvelle attestation sera émise avec les données actuelles et un nouveau numéro. L'adhérent ne pourra plus télécharger {$this->attestation()->number}.")
                    ->modalSubmitActionLabel("Remplacer l'attestation")
                    ->schema(fn (): array => [
                        $this->attestedProductsField(
                            $this->attestation()->membership,
                            array_values($this->attestation()->products->map(fn (AttestationProduct $line): int => $line->product_id)->all()),
                        ),
                        Textarea::make('replacement_reason')->label('Motif')->helperText("L'adhérent verra ce motif.")->required()->maxLength(5000)->rows(3),
                    ])
                    ->extraModalFooterActions([$this->previewAttestationAction(fn () => $this->attestation()->membership)])
                    ->action(function (array $data, Action $action, AttestationIssuanceService $attestations): void {
                        $issued = null;
                        $this->runModalServiceAction($action, function (User $user) use ($attestations, $data, &$issued): void {
                            $issued = $attestations->replace($this->attestation(), $user, (array) $data['product_ids'], (string) $data['replacement_reason']);
                        }, 'Attestation remplacée');
                        $this->openAttestation($action, $issued);
                    }),
                Action::make('revokeAttestation')
                    ->label('Révoquer')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => $this->isInForce() && $this->userCan('revoke', $this->attestation()))
                    ->modalDescription("Cette action est définitive. L'adhérent ne pourra plus télécharger l'attestation, mais un exemplaire déjà téléchargé reste en circulation.")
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
