<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Concerns\IssuesAttestations;
use App\Filament\Resources\Attestations\Tables\AttestationsTable;
use App\Models\Company;
use App\Models\Membership;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

class AttestationsRelationManager extends RelationManager
{
    use IssuesAttestations;

    protected static string $relationship = 'attestations';

    protected static ?string $title = 'Attestations';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $table = AttestationsTable::configure($table)
            ->modelLabel('attestation')
            ->pluralModelLabel('attestations')
            ->filters([])
            ->headerActions([
                $this->issueAttestationAction(fn (): ?Membership => $this->activeMembership()),
            ]);

        $table->getColumn('company.legal_name')?->hidden();

        return $table;
    }

    private function activeMembership(): ?Membership
    {
        $company = $this->getOwnerRecord();

        return $company instanceof Company ? $company->memberships()->coveringToday()->first() : null;
    }
}
