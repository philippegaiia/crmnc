<?php

use App\Enums\CompanyCommercialStatus;
use App\Models\CommercialStatusHistory;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use App\Services\CompanyStatusService;
use App\Services\MembershipActivationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->manager = User::factory()->gestionnaire()->create();
    $this->statuses = app(CompanyStatusService::class);
});

it('records the first status with its author', function () {
    $this->actingAs($this->manager);
    $company = Company::factory()->create(['commercial_status' => CompanyCommercialStatus::Prospect]);

    expect($company->statusHistory()->sole())
        ->from_status->toBeNull()
        ->to_status->toBe(CompanyCommercialStatus::Prospect)
        ->changed_by->toBe($this->manager->getKey());
});

it('changes the status and records who, when, from, to and why', function () {
    $company = Company::factory()->create();

    $changed = $this->statuses->change($company, $this->manager, CompanyCommercialStatus::Relance, '  Sans nouvelles depuis le salon ');

    expect($changed->commercial_status)->toBe(CompanyCommercialStatus::Relance)
        ->and($company->statusHistory()->latest('id')->first())
        ->from_status->toBe(CompanyCommercialStatus::DemandeInfo)
        ->to_status->toBe(CompanyCommercialStatus::Relance)
        ->reason->toBe('Sans nouvelles depuis le salon')
        ->changed_by->toBe($this->manager->getKey())
        ->created_at->equalTo(now())->toBeTrue();
});

it('allows a move backwards without a reason', function () {
    $company = Company::factory()->create(['commercial_status' => CompanyCommercialStatus::Relance]);

    $this->statuses->change($company, $this->manager, CompanyCommercialStatus::Prospect);

    expect($company->refresh()->commercial_status)->toBe(CompanyCommercialStatus::Prospect);
});

it('requires a reason to close and to reopen', function (CompanyCommercialStatus $from, CompanyCommercialStatus $to) {
    $company = Company::factory()->create(['commercial_status' => $from]);

    expect(fn () => $this->statuses->change($company, $this->manager, $to, '  '))->toThrow(ValidationException::class, 'motif')
        ->and($company->refresh()->commercial_status)->toBe($from)
        ->and($company->statusHistory()->count())->toBe(1);

    $this->statuses->change($company, $this->manager, $to, 'Motif');
    expect($company->refresh()->commercial_status)->toBe($to);
})->with([
    [CompanyCommercialStatus::Prospect, CompanyCommercialStatus::SansSuite],
    [CompanyCommercialStatus::SansSuite, CompanyCommercialStatus::Prospect],
]);

it('refuses the status the company already has, even when the page is outdated', function () {
    $company = Company::factory()->create();
    $outdated = $company->fresh();
    $this->statuses->change($company, $this->manager, CompanyCommercialStatus::Prospect);

    expect(fn () => $this->statuses->change($outdated, $this->manager, CompanyCommercialStatus::Prospect))->toThrow(ValidationException::class)
        ->and($company->statusHistory()->count())->toBe(2);
});

it('is reserved to the association managers', function (string $role) {
    $company = Company::factory()->create();
    $user = match ($role) {
        'evaluateur' => User::factory()->evaluateur()->create(),
        'adherent' => User::factory()->adherent($company)->create(),
        'inactive' => User::factory()->gestionnaire()->create(['is_active' => false]),
    };

    expect(fn () => $this->statuses->change($company, $user, CompanyCommercialStatus::Prospect))->toThrow(AuthorizationException::class);
})->with(['evaluateur', 'adherent', 'inactive']);

it('refuses any other way to change the status or the history', function () {
    $company = Company::factory()->create();
    $row = $company->statusHistory()->sole();

    expect(fn () => $company->update(['commercial_status' => CompanyCommercialStatus::Converti]))->toThrow(ValidationException::class)
        ->and(fn () => $row->update(['reason' => 'Autre']))->toThrow(ValidationException::class)
        ->and(fn () => $row->delete())->toThrow(ValidationException::class);
});

it('converts the company when a membership is activated', function (CompanyCommercialStatus $from, int $rows) {
    $membership = Membership::factory()->for(Company::factory()->create(['commercial_status' => $from]))->create();

    app(MembershipActivationService::class)->activate($membership, $this->manager);

    $history = CommercialStatusHistory::query()->where('company_id', $membership->company_id)->orderBy('id')->get();
    expect($membership->company->refresh()->commercial_status)->toBe(CompanyCommercialStatus::Converti)
        ->and($history)->toHaveCount($rows);

    if ($rows === 2) {
        expect($history->last())->reason->toBe('Adhésion activée')->changed_by->toBe($this->manager->getKey());
    }
})->with([
    'prospect' => [CompanyCommercialStatus::Prospect, 2],
    'closed' => [CompanyCommercialStatus::SansSuite, 2],
    'already converted' => [CompanyCommercialStatus::Converti, 1],
]);

it('keeps the author of a change', function () {
    $this->statuses->change(Company::factory()->create(), $this->manager, CompanyCommercialStatus::Prospect);

    expect($this->manager->hasRecordedActions())->toBeTrue();
});

it('gives an opening line to the companies that existed before the history', function () {
    $company = Company::factory()->create(['commercial_status' => CompanyCommercialStatus::DossierEnvoye, 'created_at' => now()->subMonth()]);
    $migration = require collect(glob(database_path('migrations/*_create_commercial_status_histories_table.php')))->sole();

    $migration->down();
    $migration->up();

    expect($company->statusHistory()->sole())
        ->from_status->toBeNull()
        ->to_status->toBe(CompanyCommercialStatus::DossierEnvoye)
        ->changed_by->toBeNull()
        ->created_at->equalTo($company->created_at)->toBeTrue();
});
