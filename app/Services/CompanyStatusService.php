<?php

namespace App\Services;

use App\Enums\CompanyCommercialStatus;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The only way to change a company's commercial status; every change leaves a history row (BUILD_SPEC §6 rule 10).
 */
class CompanyStatusService
{
    public function change(Company $company, User $actor, CompanyCommercialStatus $to, ?string $reason = null): Company
    {
        Gate::forUser($actor)->authorize('changeStatus', $company);

        $reason = trim((string) $reason) ?: null;

        if ($reason !== null && mb_strlen($reason) > 5000) {
            throw ValidationException::withMessages(['reason' => 'Le motif ne peut pas dépasser 5000 caractères.']);
        }

        return DB::transaction(function () use ($company, $actor, $to, $reason): Company {
            $from = $this->currentStatus($company);

            if ($from === $to) {
                throw ValidationException::withMessages(['status' => "La société est déjà au statut « {$to->getLabel()} »."]);
            }

            if ($reason === null && self::requiresReason($from, $to)) {
                throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire pour classer une société sans suite ou pour la rouvrir.']);
            }

            return $this->store($company, $actor, $from, $to, $reason);
        });
    }

    /**
     * A company whose membership starts is converted, whatever its status was.
     */
    public function convert(Company $company, User $actor, string $reason): void
    {
        DB::transaction(function () use ($company, $actor, $reason): void {
            $from = $this->currentStatus($company);

            if ($from !== CompanyCommercialStatus::Converti) {
                $this->store($company, $actor, $from, CompanyCommercialStatus::Converti, $reason);
            }
        });
    }

    public static function requiresReason(CompanyCommercialStatus $from, ?CompanyCommercialStatus $to): bool
    {
        return in_array(CompanyCommercialStatus::SansSuite, [$from, $to], true);
    }

    private function currentStatus(Company $company): CompanyCommercialStatus
    {
        return Company::query()->withTrashed()->whereKey($company->getKey())->firstOrFail()->commercial_status;
    }

    private function store(Company $company, User $actor, CompanyCommercialStatus $from, CompanyCommercialStatus $to, ?string $reason): Company
    {
        $updatedRows = Company::query()
            ->withTrashed()
            ->whereKey($company->getKey())
            ->where('commercial_status', $from)
            ->update(['commercial_status' => $to, 'updated_at' => now()]);

        if ($updatedRows === 0) {
            throw ValidationException::withMessages(['status' => "Le statut vient d'être modifié par une autre personne."]);
        }

        $company->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'changed_by' => $actor->getKey(),
        ]);

        return $company->refresh();
    }
}
