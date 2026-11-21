<?php

namespace App\Services;

use App\Enums\FormulaVersionStatus;
use App\Models\FormulaVersion;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Readiness gate, submission and freeze of a formula version (BUILD_SPEC §5, §6 rules 3 and 5).
 */
class FormulaVersionSubmissionService
{
    public function __construct(
        private readonly FormulaReadinessService $readinessService,
    ) {}

    public function submit(FormulaVersion $version, User $submitter): FormulaVersion
    {
        Gate::forUser($submitter)->authorize('view', $version);

        $freshVersion = FormulaVersion::query()->whereKey($version->getKey())->firstOrFail();

        if ($freshVersion->isSubmitted()) {
            throw $this->alreadySubmitted();
        }

        Gate::forUser($submitter)->authorize('submit', $freshVersion);

        $readiness = $this->readinessService->assess($freshVersion);

        if (! $readiness['is_ready']) {
            throw ValidationException::withMessages([
                'formula' => collect($readiness['checks'])
                    ->reject(fn (array $check): bool => $check['passed'])
                    ->map(fn (array $check): string => "{$check['label']} : {$check['detail']}")
                    ->values()
                    ->all(),
            ]);
        }

        $updatedRows = FormulaVersion::query()
            ->whereKey($freshVersion->getKey())
            ->whereNull('submitted_at')
            ->update([
                'submitted_at' => now(),
                'workflow_status' => FormulaVersionStatus::Soumis->value,
                'updated_at' => now(),
            ]);

        if ($updatedRows === 0) {
            throw $this->alreadySubmitted();
        }

        return $freshVersion->refresh();
    }

    private function alreadySubmitted(): ValidationException
    {
        return ValidationException::withMessages([
            'formula' => 'Cette version a déjà été soumise.',
        ]);
    }
}
