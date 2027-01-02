<?php

use App\Filament\Pages\ManageSettings;
use App\Models\Formula;
use App\Models\FormulaLine;
use App\Models\FormulaVersion;
use App\Models\User;
use App\Services\FormulaReadinessService;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->settings = app(SettingsService::class);
    $this->values = fn (array $changes = []): array => [
        'sla_days' => 15,
        'total_tolerance' => 0.01,
        'criteria' => $this->settings->criteria(),
        ...$changes,
    ];
});

it('uses the defaults until an administrator changes them', function () {
    expect($this->settings->slaDays())->toBe(15)
        ->and($this->settings->totalTolerance())->toBe(0.01)
        ->and($this->settings->criteria())->not->toBeEmpty()
        ->and($this->settings->gridVersion())->toBe(1);
});

it('raises the checklist version only when the checklist changes', function () {
    $this->settings->update(($this->values)(['sla_days' => 20]), $this->admin);

    expect($this->settings->slaDays())->toBe(20)
        ->and($this->settings->gridVersion())->toBe(1);

    $this->settings->update(($this->values)(['criteria' => [['label' => 'Nouveau critère', 'is_required' => false]]]), $this->admin);

    expect($this->settings->gridVersion())->toBe(2)
        ->and($this->settings->criteria())->toBe([['label' => 'Nouveau critère', 'is_required' => false]]);
});

it('rejects values outside their bounds', function (array $changes) {
    expect(fn () => $this->settings->update(($this->values)($changes), $this->admin))->toThrow(ValidationException::class);
})->with([
    'no day' => [['sla_days' => 0]],
    'negative tolerance' => [['total_tolerance' => -0.1]],
    'huge tolerance' => [['total_tolerance' => 2]],
    'empty checklist' => [['criteria' => []]],
]);

it('only lets administrators change settings', function (string $role) {
    $user = User::factory()->{$role}()->create();

    expect(fn () => $this->settings->update(($this->values)(), $user))->toThrow(AuthorizationException::class);

    $this->actingAs($user)->get('/admin/parametres')->assertForbidden();
})->with(['gestionnaire', 'evaluateur', 'adherent']);

it('applies the configured tolerance to formula readiness', function () {
    $version = FormulaVersion::factory()->for(Formula::factory())->create();
    FormulaLine::factory()->for($version, 'version')->create(['percentage' => 99.9]);
    $totalPasses = fn (): bool => collect(app(FormulaReadinessService::class)->assess($version->refresh())['checks'])
        ->keyBy('key')['total_100']['passed'];

    expect($totalPasses())->toBeFalse();

    $this->settings->update(($this->values)(['total_tolerance' => 0.1]), $this->admin);

    expect($totalPasses())->toBeTrue();
});

it('saves the settings page', function () {
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
    $undoRepeaterFake = Repeater::fake();

    livewire(ManageSettings::class)
        ->assertSchemaStateSet(['sla_days' => 15])
        ->fillForm(['sla_days' => 30, 'criteria' => [['label' => 'Critère unique', 'is_required' => true]]])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $undoRepeaterFake();

    expect($this->settings->slaDays())->toBe(30)
        ->and($this->settings->criteria()[0]['label'])->toBe('Critère unique');
});
