<?php

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ViewCompany;
use App\Models\Company;
use App\Models\User;
use App\Services\SettingsService;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->company = Company::factory()->create(['legal_name' => 'Rucher SARL', 'usual_name' => 'Le Rucher', 'city' => 'Cahors', 'phone' => '0102030405', 'email' => null]);
    $this->settings = fn (): SettingsService => app(SettingsService::class);
    $this->values = fn (array $changes = []): array => ['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => ($this->settings)()->criteria(), ...$changes];
});

it('keeps the register closed until an administrator opens it', function () {
    expect(($this->settings)()->isPublicRegisterOpen())->toBeFalse()
        ->and(($this->settings)()->publicRegisterText())->toContain('dérogation');

    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
    livewire(ManageSettings::class)
        ->assertSchemaStateSet(['register_is_open' => false])
        ->fillForm(['register_is_open' => true, 'register_text' => 'Nouveau texte'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->settings)()->isPublicRegisterOpen())->toBeTrue()
        ->and(($this->settings)()->publicRegisterText())->toBe('Nouveau texte');

    livewire(ManageSettings::class)->fillForm(['register_is_open' => false])->call('save')->assertHasNoFormErrors();
    expect(($this->settings)()->isPublicRegisterOpen())->toBeFalse();
});

it('leaves the register as it is when other settings are saved', function () {
    ($this->settings)()->update(($this->values)(['register_is_open' => true]), $this->admin);
    ($this->settings)()->update(($this->values)(['sla_days' => 20]), $this->admin);

    expect(($this->settings)()->isPublicRegisterOpen())->toBeTrue();
});

it('refuses an empty or too long register text', function (string $text) {
    expect(fn () => ($this->settings)()->update(($this->values)(['register_text' => $text]), $this->admin))->toThrow(ValidationException::class);
})->with(['', str_repeat('a', 1001)]);

it('lets staff change the names and the listing of a company', function () {
    $this->actingAs(User::factory()->gestionnaire()->create());
    Filament::setCurrentPanel('admin');

    livewire(EditCompany::class, ['record' => $this->company->getRouteKey()])
        ->assertSchemaStateSet(['is_listed_publicly' => true])
        ->fillForm(['legal_name' => 'Rucher SAS', 'usual_name' => 'Rucher', 'is_listed_publicly' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->refresh())->legal_name->toBe('Rucher SAS')->usual_name->toBe('Rucher')->is_listed_publicly->toBeFalse();
});

it('lets members change their town but neither their names nor the listing, even with a forged request', function () {
    $this->actingAs(User::factory()->adherent($this->company)->create());
    Filament::setCurrentPanel('portal');

    livewire(EditCompany::class, ['record' => $this->company->getRouteKey()])
        ->assertFormFieldDisabled('legal_name')
        ->assertFormFieldDisabled('usual_name')
        ->assertFormFieldDisabled('is_listed_publicly')
        ->set('data.legal_name', 'Marque célèbre')
        ->set('data.usual_name', 'Marque célèbre')
        ->set('data.is_listed_publicly', false)
        ->set('data.city', 'Arles')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->refresh())
        ->legal_name->toBe('Rucher SARL')
        ->usual_name->toBe('Le Rucher')
        ->is_listed_publicly->toBeTrue()
        ->city->toBe('Arles');
});

it('tells members whether their company is in the register', function (bool $listed, string $label) {
    $this->company->update(['is_listed_publicly' => $listed]);
    $this->actingAs(User::factory()->adherent($this->company)->create());
    Filament::setCurrentPanel('portal');

    livewire(ViewCompany::class, ['record' => $this->company->getRouteKey()])->assertSee('Registre public')->assertSee($label);
})->with([[true, 'Affichée pendant l’adhésion'], [false, 'Non affichée']]);
