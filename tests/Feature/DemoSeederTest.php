<?php

use App\Enums\AttestationStatus;
use App\Enums\CompanyCommercialStatus;
use App\Enums\DerogationScope;
use App\Enums\DerogationStatus;
use App\Enums\EvaluationStatus;
use App\Enums\IngredientReviewStatus;
use App\Enums\MembershipPaymentStatus;
use App\Enums\UserRole;
use App\Models\Activity;
use App\Models\Attestation;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AttestationIssuanceService;
use App\Services\FormulaReadinessService;
use App\Services\MembershipPaymentStatusService;
use App\Services\ParisCalendar;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\SupplierSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config()->set('demo.password', 'mot-de-passe-de-test');
});

it('creates no account outside local and testing', function (string $seeder) {
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app($seeder)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'local')
        ->and(User::query()->count())->toBe(0)
        ->and(Company::query()->count())->toBe(0);
})->with([DatabaseSeeder::class, UserSeeder::class, DemoSeeder::class]);

it('creates no account without a configured password', function (string $seeder) {
    config()->set('demo.password', '');

    expect(fn () => app($seeder)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'SEED_USER_PASSWORD')
        ->and(User::query()->count())->toBe(0);
})->with([DatabaseSeeder::class, UserSeeder::class, DemoSeeder::class]);

it('uses the configured password and keeps the one of an existing account', function () {
    User::factory()->admin()->create(['email' => 'phil@mail.com', 'password' => 'choisi-par-moi']);

    $this->seed();

    expect(Hash::check('choisi-par-moi', User::query()->where('email', 'phil@mail.com')->sole()->password))->toBeTrue()
        ->and(Hash::check('mot-de-passe-de-test', User::query()->where('email', 'ines@crmnc.test')->sole()->password))->toBeTrue();
});

it('creates the accounts named in the README', function () {
    $this->seed();

    $roles = User::query()->where('email', 'like', '%@crmnc.test')->pluck('role', 'email')->all();

    expect($roles)->toEqualCanonicalizing([
        'admin@crmnc.test' => UserRole::Admin,
        'ines@crmnc.test' => UserRole::Gestionnaire,
        'comite@crmnc.test' => UserRole::Evaluateur,
        'adherent@crmnc.test' => UserRole::Adherent,
        'cremes@crmnc.test' => UserRole::Adherent,
    ]);
});

it('tells the story of an established member', function () {
    $this->seed();
    $today = ParisCalendar::today();
    $company = Company::query()->where('legal_name', 'Savonnerie des Alpilles')->sole();
    [$previous, $current] = $company->memberships()->orderBy('starts_on')->get()->all();
    $attestations = $company->attestations()->orderBy('id')->get();
    $derogation = Derogation::query()->whereRelation('labIngredient', 'company_id', $company->getKey())->sole();

    expect($previous->ends_on->addDay()->equalTo($current->starts_on))->toBeTrue()
        ->and($company->isActiveMember())->toBeTrue()
        ->and($current->ends_on->between($today, $today->addDays(60)))->toBeTrue()
        ->and(app(MembershipPaymentStatusService::class)->status($current))->toBe(MembershipPaymentStatus::Partial)
        ->and($attestations)->toHaveCount(2)
        ->and($attestations[0]->membership_id)->toBe($previous->getKey())
        ->and($attestations[1]->status)->toBe(AttestationStatus::Issued)
        ->and($attestations[1]->products)->toHaveCount(2)
        ->and($attestations[0]->issued_at->isBefore($previous->ends_on))->toBeTrue()
        ->and($company->products()->distinct()->count('current_formula_version_id'))->toBe(1)
        ->and($company->products()->whereNotNull('white_label_client')->count())->toBe(1)
        ->and($derogation->scope)->toBe(DerogationScope::Line)
        ->and($derogation->status())->toBe(DerogationStatus::Active)
        ->and($derogation->expires_at->equalTo($today->addDays(45)))->toBeTrue();

    Storage::disk('local')->assertExists($attestations[1]->document->file_path);
});

it('tells the story of a laboratory whose files are in progress', function () {
    $this->seed();
    $company = Company::query()->where('legal_name', 'Laboratoire Crèmes du Vercors')->sole();
    $evaluation = FormulaEvaluation::query()->whereRelation('formulaVersion.formula', 'company_id', $company->getKey())->sole();
    $draft = FormulaVersion::query()->whereRelation('formula', 'company_id', $company->getKey())->whereNull('submitted_at')->sole();
    $reviews = IngredientReview::query()->whereRelation('labIngredient', 'company_id', $company->getKey());

    expect($evaluation->workflow_status)->toBe(EvaluationStatus::UnderStudy)
        ->and($evaluation->due_at->isSameDay(now()->addDays(6)))->toBeTrue()
        ->and(app(FormulaReadinessService::class)->assess($draft)['is_ready'])->toBeFalse()
        ->and($company->attestations()->exists())->toBeFalse()
        ->and($reviews->clone()->where('status', IngredientReviewStatus::Submitted)->count())->toBe(1)
        ->and($reviews->clone()->where('status', IngredientReviewStatus::InformationRequested)->count())->toBe(1);
});

it('leaves an attestation ready to prepare and the association settings untouched', function () {
    $this->seed();
    $company = Company::query()->where('legal_name', 'Huilerie de la Drôme')->sole();

    expect($company->isActiveMember())->toBeTrue()
        ->and($company->attestations()->exists())->toBeFalse()
        ->and(app(AttestationIssuanceService::class)->eligibleProducts($company))->toHaveCount(1)
        ->and(Setting::query()->count())->toBe(0)
        ->and(config('membership.association_address'))->toBeNull();
});

it('seeds the story twice without duplicates and gives the clock back', function () {
    $now = now();
    $count = fn (): array => array_map(
        fn (string $model): int => $model::query()->count(),
        [Company::class, User::class, LabIngredient::class, FormulaVersion::class, Product::class, Membership::class, Attestation::class, Derogation::class, Activity::class],
    );

    $this->seed();
    $first = $count();
    $this->seed();

    expect($count())->toBe($first)->and(now()->equalTo($now))->toBeTrue();
});

it('adds the story alone beside existing data, without changing it', function () {
    $this->seed([CountrySeeder::class, SupplierSeeder::class]);
    Supplier::query()->where('legal_name', 'Atlas Botanicals SARL')->update(['contact_name' => 'Modifié à la main']);
    $mine = Company::factory()->create(['legal_name' => 'Ma société']);

    $this->seed(DemoSeeder::class);

    expect(Company::query()->count())->toBe(6)
        ->and($mine->fresh()->legal_name)->toBe('Ma société')
        ->and(Supplier::query()->where('legal_name', 'Atlas Botanicals SARL')->value('contact_name'))->toBe('Modifié à la main')
        ->and(User::query()->where('email', 'phil@mail.com')->exists())->toBeFalse();
});

it('tells the follow-up of a Spanish prospect', function () {
    $this->seed();
    $company = Company::query()->where('country_code', 'ES')->where('legal_name', 'like', 'Cosmética%')->sole();

    expect($company->commercial_status)->toBe(CompanyCommercialStatus::DossierEnvoye)
        ->and($company->statusHistory()->count())->toBe(3)
        ->and($company->activities()->pluck('campaign')->unique()->all())->toBe(['Développement Espagne'])
        ->and($company->activities()->late()->count())->toBe(1)
        ->and(Activity::query()->late()->count())->toBe(1)
        ->and(Activity::query()->open()->count())->toBe(3);
});

it('leaves the last messages in the bells, on their own day', function () {
    $this->seed(DemoSeeder::class);
    $bell = fn (string $email): array => User::query()->where('email', $email)->sole()->notifications
        ->map(fn ($message): array => [$message->data['title'], $message->created_at->toDateString()])->all();

    expect($bell('cremes@crmnc.test'))->toBe([['Informations demandées', ParisCalendar::today()->subDays(3)->toDateString()]])
        ->and($bell('comite@crmnc.test'))->toBe([['Nouvel ingrédient à revoir', ParisCalendar::today()->subDays(2)->toDateString()]])
        ->and($bell('adherent@crmnc.test'))->toBe([]);
});
