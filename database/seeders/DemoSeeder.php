<?php

namespace Database\Seeders;

use App\Enums\ActivityType;
use App\Enums\CompanyCommercialStatus;
use App\Enums\CompanyOrigin;
use App\Enums\ContactRole;
use App\Enums\DerogationScope;
use App\Enums\DocumentType;
use App\Enums\EvaluationCheckResult;
use App\Enums\IngredientOrigin;
use App\Enums\IngredientRefStatus;
use App\Enums\LabelPosition;
use App\Enums\Language;
use App\Enums\OrganicCertificationStatus;
use App\Enums\OrganicEligibility;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Enums\ProductCommercialStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Country;
use App\Models\EvaluationCheck;
use App\Models\Formula;
use App\Models\FormulaVersion;
use App\Models\IngredientCategory;
use App\Models\IngredientRef;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\AttestationIssuanceService;
use App\Services\CompanyStatusService;
use App\Services\DerogationService;
use App\Services\FollowUpNotifier;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaVersionCreationService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\LabIngredientCreationService;
use App\Services\MembershipActivationService;
use App\Services\MembershipService;
use App\Services\ParisCalendar;
use App\Services\PaymentService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Concerns\CreatesDemoAccounts;
use Dompdf\Dompdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A realistic story told through the production services, each step at its own date (BUILD_SPEC §10).
 *
 * It only adds records, and does nothing when the story is already there.
 */
class DemoSeeder extends Seeder
{
    use CreatesDemoAccounts;

    private const string MAIN_COMPANY = 'Savonnerie des Alpilles';

    private const array DEMO_ASSOCIATION = [
        'membership.association_address' => "1 place de la Démonstration\n13000 Marseille",
        'membership.signatory_name' => 'Signataire de démonstration',
        'membership.signatory_role' => 'Présidence',
    ];

    private CarbonImmutable $today;

    private User $manager;

    private User $evaluator;

    private string $samplePdf;

    public function run(): void
    {
        $this->ensureDemoAccountsAllowed();

        if (Company::query()->withTrashed()->where('legal_name', self::MAIN_COMPANY)->exists()) {
            return;
        }

        $clock = Carbon::getTestNow();
        $notifications = Notification::getFacadeRoot();
        $settings = array_intersect_key(config()->array('membership'), array_flip(['association_address', 'signatory_name', 'signatory_role']));
        config(self::DEMO_ASSOCIATION);
        Notification::fake();

        try {
            DB::transaction(function (): void {
                $this->today = ParisCalendar::today();
                $this->prepare();
                $this->establishedMember();
                $this->filesInProgress();
                $this->attestationToPrepare();
                $this->prospects();
            });
        } finally {
            Notification::swap($notifications);
            Carbon::setTestNow($clock);

            foreach ($settings as $key => $value) {
                config()->set("membership.{$key}", $value);
            }
        }

        $this->recentMessages();
    }

    /**
     * The story is told in silence, then the last messages are sent on their own day: otherwise the bell would show two years of news at once.
     */
    private function recentMessages(): void
    {
        $notifier = app(FollowUpNotifier::class);
        $member = User::query()->where('email', 'cremes@crmnc.test')->sole();
        $review = fn (string $name): IngredientReview => IngredientReview::query()
            ->whereRelation('labIngredient', 'commercial_name', $name)
            ->whereRelation('labIngredient', 'company_id', $member->company_id)
            ->latest('id')
            ->firstOrFail();

        $this->onDay($this->today->subDays(3), fn () => $notifier->ingredientReviewed($review('Aloe vera 200:1'), $this->evaluator));
        $this->onDay($this->today->subDays(2), fn () => $notifier->ingredientSubmitted($review('Extrait de mauve'), $member));
    }

    /**
     * Do something as if it were 10:00 in Paris, that many days from today.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $step
     * @return TResult
     */
    private function onDay(CarbonImmutable $day, Closure $step): mixed
    {
        $clock = Carbon::getTestNow();
        Carbon::setTestNow(CarbonImmutable::parse($day->toDateString().' 10:00', ParisCalendar::timezone())->utc());

        try {
            return $step();
        } finally {
            Carbon::setTestNow($clock);
        }
    }

    private function prepare(): void
    {
        foreach ([
            Country::class => CountrySeeder::class,
            IngredientCategory::class => IngredientCategorySeeder::class,
            IngredientRef::class => IngredientRefSeeder::class,
            Supplier::class => SupplierSeeder::class,
        ] as $model => $seeder) {
            if ($model::query()->doesntExist()) {
                $this->call($seeder, silent: true);
            }
        }

        $this->demoAccount('admin@crmnc.test', 'Admin Démo', UserRole::Admin);
        $this->manager = $this->demoAccount('ines@crmnc.test', 'Inès Démo', UserRole::Gestionnaire);
        $this->evaluator = $this->demoAccount('comite@crmnc.test', 'Comité Démo', UserRole::Evaluateur);

        foreach (['Saponification à froid', 'Émulsion', 'Huile pure', 'Baume', 'Shampoing solide', 'Déodorant'] as $name) {
            ProductCategory::query()->firstOrCreate(['name' => $name], ['is_active' => true]);
        }

        foreach ([
            ['Huile de coco', 'COCOS NUCIFERA OIL', 'Huiles et beurres végétaux', IngredientOrigin::Vegetale, IngredientRefStatus::Valide],
            ["Huile d'olive", 'OLEA EUROPAEA FRUIT OIL', 'Huiles et beurres végétaux', IngredientOrigin::Vegetale, IngredientRefStatus::Valide],
            ['Hydroxyde de sodium', 'SODIUM HYDROXIDE', 'Correcteurs et auxiliaires', IngredientOrigin::Minerale, IngredientRefStatus::Valide],
            ['Extrait de mauve', 'MALVA SYLVESTRIS FLOWER EXTRACT', 'Actifs cosmétiques', IngredientOrigin::Vegetale, IngredientRefStatus::AValider],
        ] as [$name, $inci, $category, $origin, $status]) {
            IngredientRef::query()->firstOrCreate(['normalized_inci' => $inci], [
                'ingredient_category_id' => IngredientCategory::query()->where('name', $category)->valueOrFail('id'),
                'display_name' => $name,
                'synonyms' => [],
                'origin' => $origin,
                'label_position' => LabelPosition::Autorise,
                'organic_eligibility' => $origin === IngredientOrigin::Vegetale ? OrganicEligibility::Oui : OrganicEligibility::Non,
                'status' => $status,
            ]);
        }

        $pdf = new Dompdf;
        $pdf->loadHtml('<h1>Document de démonstration</h1><p>Ce fichier remplace une vraie fiche technique.</p>');
        $pdf->render();
        $this->samplePdf = (string) $pdf->output();
    }

    /**
     * Two consecutive memberships, each with its attestation, and a soap formula used by two products.
     */
    private function establishedMember(): void
    {
        $currentStart = $this->today->addDays(41)->subMonthsNoOverflow(12);
        $joined = $currentStart->subMonthsNoOverflow(12);

        $company = $this->onDay($joined->subDays(60), fn (): Company => $this->company(self::MAIN_COMPANY, 'Saponification à froid', [
            'origin' => CompanyOrigin::Salon,
            'address_line_1' => '12 chemin des Oliviers',
            'postal_code' => '13520',
            'city' => 'Maussane-les-Alpilles',
            'region' => 'Provence-Alpes-Côte d’Azur',
            'email' => 'bonjour@savonnerie-alpilles.test',
            'website' => 'https://savonnerie-alpilles.test',
        ], ['Marion', 'Vidal', ContactRole::Dirigeant]));
        $member = $this->onDay($joined, fn (): User => $this->demoAccount('adherent@crmnc.test', 'Marion Vidal', UserRole::Adherent, $company));
        $this->membership($company, $joined, 150, 150);

        $olive = $this->approvedIngredient($company, $member, $joined->addDays(3), 'OLEA EUROPAEA FRUIT OIL', 'Atlas Botanicals SARL', "Huile d'olive vierge bio", 'AB-OLI-10');
        $coco = $this->approvedIngredient($company, $member, $joined->addDays(3), 'COCOS NUCIFERA OIL', 'Atlas Botanicals SARL', 'Huile de coco vierge bio', 'AB-COC-02');
        $this->approvedIngredient($company, $member, $joined->addDays(90), 'COCOS NUCIFERA OIL', 'BioLipids Europe GmbH', 'Huile de coco désodorisée', 'BL-COC-D');
        $soda = $this->approvedIngredient($company, $member, $joined->addDays(3), 'SODIUM HYDROXIDE', 'BioLipids Europe GmbH', 'Soude en perles', 'BL-NAOH', OrganicCertificationStatus::Conventional);
        $water = $this->approvedIngredient($company, $member, $joined->addDays(3), 'AQUA', 'Aromatics Provence SAS', 'Eau déminéralisée', 'AP-EAU', OrganicCertificationStatus::Conventional);
        $perfume = $this->onDay($joined->addDays(3), fn (): LabIngredient => $this->submittedIngredient($company, $member, 'PARFUM', 'Aromatics Provence SAS', 'Parfum miel doux', 'AP-MIEL', OrganicCertificationStatus::Conventional));
        $this->onDay($joined->addDays(8), fn () => app(IngredientReviewDecisionService::class)->refuse($perfume->latestReview()->firstOrFail(), $this->evaluator, 'Composition allergène incomplète.'));

        $version = $this->draft($company, $member, $joined->addDays(9), 'SAVON-MIEL', 'Savon surgras au miel.', [
            [$olive, 52], [$coco, 20], [$water, 18], [$soda, 9], [$perfume, 1],
        ]);
        $this->onDay($joined->addDays(10), fn () => app(DerogationService::class)->grant($perfume, $this->evaluator, [
            'scope' => DerogationScope::Line,
            'formula_line_id' => $version->lines()->where('lab_ingredient_id', $perfume->getKey())->valueOrFail('id'),
            'reason' => 'Parfum toléré à 1 % en attendant une référence mieux documentée.',
            'effective_from' => ParisCalendar::today()->toDateString(),
            'expires_at' => $this->today->addDays(45)->toDateString(),
        ]));
        $this->acceptedFormula($version, $member, $joined->addDays(12));

        $products = $this->onDay($joined->addDays(24), fn (): array => [
            $this->product($company, 'Saponification à froid', 'Savon au miel', 'Savonnerie des Alpilles', $version),
            $this->product($company, 'Saponification à froid', 'Savon doré', 'Maison Lou', $version, 'Maison Lou'),
        ]);
        $this->attestation($company->memberships()->firstOrFail(), $joined->addDays(25), $products);

        $current = $this->membership($company, $currentStart, 180, 100);
        $this->attestation($current, $currentStart->addDays(6), $products);

        $this->done($company, $currentStart->addDays(10), ActivityType::MarketingKitSent, 'Kit 2 : affiches et autocollants.');
        $this->done($company, $this->today->subDays(50), ActivityType::BacklinkChecked, 'Lien présent en pied de page.');
        $this->done($company, $this->today->subDays(12), ActivityType::Call, 'Satisfaite, souhaite renouveler. Solde promis avant la fin du mois.');
        $this->task($company, $this->today->subDays(5), $this->today->addDays(10), ActivityType::FollowUp, "Relancer pour le solde et le renouvellement de l'adhésion.");
    }

    /**
     * One formula under study, due in six days; another waiting for its ingredients. BUILD_SPEC §6 forbids submitting the second.
     */
    private function filesInProgress(): void
    {
        $joined = $this->today->subDays(70);
        $company = $this->onDay($joined->subDays(30), fn (): Company => $this->company('Laboratoire Crèmes du Vercors', 'Émulsion', [
            'origin' => CompanyOrigin::BoucheAOreille,
            'address_line_1' => '4 route du Col',
            'postal_code' => '26420',
            'city' => 'La Chapelle-en-Vercors',
            'region' => 'Auvergne-Rhône-Alpes',
            'email' => 'contact@cremes-vercors.test',
        ], ['Hugo', 'Ferrand', ContactRole::Formulation]));
        $member = $this->onDay($joined, fn (): User => $this->demoAccount('cremes@crmnc.test', 'Hugo Ferrand', UserRole::Adherent, $company));
        $this->membership($company, $joined, 180, 180);

        $water = $this->approvedIngredient($company, $member, $joined->addDays(5), 'AQUA', 'Aromatics Provence SAS', 'Eau purifiée', 'AP-EAU', OrganicCertificationStatus::Conventional);
        $shea = $this->approvedIngredient($company, $member, $joined->addDays(5), 'BUTYROSPERMUM PARKII BUTTER', 'Atlas Botanicals SARL', 'Beurre de karité brut bio', 'AB-KAR-01', validUntil: $this->today->addDays(30));
        $emulsifier = $this->approvedIngredient($company, $member, $joined->addDays(5), 'GLYCERYL STEARATE CITRATE', 'BioLipids Europe GmbH', 'Émulsifiant GSC', 'BL-GSC', OrganicCertificationStatus::Conventional);

        $slaDays = app(SettingsService::class)->slaDays();
        $completeOn = $this->today->addDays(min(6, $slaDays - 1) - $slaDays);
        $handCream = $this->draft($company, $member, $completeOn->subDays(3), 'CREME-MAINS', 'Crème mains au karité.', [[$water, 70], [$shea, 22], [$emulsifier, 8]]);
        $this->onDay($completeOn->subDay(), fn () => app(FormulaVersionSubmissionService::class)->submit($handCream, $member));
        $this->onDay($completeOn, fn () => app(FormulaEvaluationService::class)->markComplete($handCream->evaluation()->firstOrFail(), $this->evaluator));
        $this->onDay($completeOn->subDays(3), fn (): Product => $this->product($company, 'Émulsion', 'Crème mains au karité', 'Crèmes du Vercors', $handCream));

        $aloe = $this->onDay($this->today->subDays(6), fn (): LabIngredient => $this->submittedIngredient($company, $member, 'ALOE BARBADENSIS LEAF JUICE POWDER', 'Iberian Natural Ingredients SL', 'Aloe vera 200:1', 'INI-ALO'));
        $this->onDay($this->today->subDays(3), fn () => app(IngredientReviewDecisionService::class)->requestInformation($aloe->latestReview()->firstOrFail(), $this->evaluator, 'Merci de joindre le certificat biologique en cours de validité.'));
        $mallow = $this->onDay($this->today->subDays(2), fn (): LabIngredient => $this->submittedIngredient($company, $member, 'MALVA SYLVESTRIS FLOWER EXTRACT', 'Atlas Botanicals SARL', 'Extrait de mauve', 'AB-MAU'));
        $faceCream = $this->draft($company, $member, $this->today->subDays(2), 'CREME-VISAGE', 'Crème visage à la mauve.', [[$water, 72], [$shea, 15], [$emulsifier, 8], [$mallow, 4], [$aloe, 1]]);
        $this->onDay($this->today->subDays(2), fn (): Product => $this->product($company, 'Émulsion', 'Crème visage à la mauve', 'Crèmes du Vercors', $faceCream));
    }

    private function attestationToPrepare(): void
    {
        $joined = $this->today->subDays(40);
        $company = $this->onDay($joined->subDays(20), fn (): Company => $this->company('Huilerie de la Drôme', 'Huile pure', [
            'origin' => CompanyOrigin::Recommandation,
            'address_line_1' => '9 quai de la Drôme',
            'postal_code' => '26400',
            'city' => 'Crest',
            'region' => 'Auvergne-Rhône-Alpes',
            'email' => 'contact@huilerie-drome.test',
        ], ['Nadège', 'Roche', ContactRole::Dirigeant]));
        $this->membership($company, $joined, 180, 180);

        $sunflower = $this->approvedIngredient($company, $this->manager, $joined->addDays(2), 'HELIANTHUS ANNUUS SEED OIL', 'BioLipids Europe GmbH', 'Huile de tournesol bio', 'BL-SUN-ORG');
        $version = $this->draft($company, $this->manager, $joined->addDays(10), 'HUILE-CORPS', 'Huile de tournesol pure.', [[$sunflower, 100]]);
        $this->acceptedFormula($version, $this->manager, $joined->addDays(12));
        $this->onDay($joined->addDays(25), fn (): Product => $this->product($company, 'Huile pure', 'Huile corps au tournesol', 'Huilerie de la Drôme', $version));
    }

    private function prospects(): void
    {
        $spanish = $this->onDay($this->today->subDays(35), fn (): Company => $this->company('Cosmética Verde Andalucía SL', 'Shampoing solide', [
            'commercial_status' => CompanyCommercialStatus::DemandeInfo,
            'origin' => CompanyOrigin::SiteWeb,
            'preferred_language' => Language::Spanish,
            'address_line_1' => 'Calle Romero 8',
            'postal_code' => '41003',
            'city' => 'Sevilla',
            'region' => 'Andalucía',
            'country_code' => 'ES',
            'email' => 'hola@cosmetica-verde.test',
        ], ['Elena', 'Morales', ContactRole::Dirigeant]));
        $this->onDay($this->today->subDays(30), fn () => app(CompanyStatusService::class)->change($spanish, $this->manager, CompanyCommercialStatus::Prospect, 'Gamme compatible avec le cahier des charges.'));
        $this->done($spanish, $this->today->subDays(21), ActivityType::StandardFileSent, 'Dossier type envoyé en espagnol.', 'Développement Espagne');
        $this->onDay($this->today->subDays(21), fn () => app(CompanyStatusService::class)->change($spanish, $this->manager, CompanyCommercialStatus::DossierEnvoye));
        $this->task($spanish, $this->today->subDays(21), $this->today->subDays(3), ActivityType::FollowUp, 'Vérifier la bonne réception du dossier.', 'Développement Espagne');

        $sage = $this->onDay($this->today->subDays(4), fn (): Company => $this->company('Atelier Sauge', 'Déodorant', [
            'commercial_status' => CompanyCommercialStatus::DemandeInfo,
            'origin' => CompanyOrigin::LinkedIn,
            'postal_code' => '35000',
            'city' => 'Rennes',
            'region' => 'Bretagne',
            'email' => 'contact@atelier-sauge.test',
        ], ['Camille', 'Le Goff', ContactRole::Dirigeant]));
        $this->task($sage, $this->today->subDays(4), $this->today->addDay(), ActivityType::Call, 'Présenter l’association et les conditions d’adhésion.');
    }

    private function done(Company $company, CarbonImmutable $day, ActivityType $type, string $comment, ?string $campaign = null): void
    {
        $this->onDay($day, fn () => app(ActivityService::class)->record($company, $this->manager, [
            'type' => $type,
            'done_on' => $day->toDateString(),
            'contact_id' => $company->contacts()->value('id'),
            'comment' => $comment,
            'campaign' => $campaign,
        ]));
    }

    private function task(Company $company, CarbonImmutable $createdOn, CarbonImmutable $plannedOn, ActivityType $type, string $comment, ?string $campaign = null): void
    {
        $this->onDay($createdOn, fn () => app(ActivityService::class)->plan($company, $this->manager, [
            'type' => $type,
            'planned_on' => $plannedOn->toDateString(),
            'owner_id' => $this->manager->getKey(),
            'contact_id' => $company->contacts()->value('id'),
            'comment' => $comment,
            'campaign' => $campaign,
        ]));
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array{string, string, ContactRole}  $contact
     */
    private function company(string $name, string $category, array $details, array $contact): Company
    {
        $company = Company::query()->create([
            'legal_name' => $name,
            'commercial_status' => CompanyCommercialStatus::Prospect,
            'preferred_language' => Language::French,
            'country_code' => 'FR',
            'notes_internal' => 'Société de démonstration.',
            ...$details,
        ]);
        $company->productCategories()->attach(ProductCategory::query()->where('name', $category)->valueOrFail('id'));
        $company->contacts()->create([
            'first_name' => $contact[0],
            'last_name' => $contact[1],
            'role' => $contact[2],
            'email' => Str::slug($contact[0]).'@'.Str::after((string) $company->email, '@'),
            'is_primary' => true,
            'is_active' => true,
            'preferred_language' => $company->preferred_language,
        ]);

        return $company;
    }

    private function membership(Company $company, CarbonImmutable $start, int $due, int $received): Membership
    {
        return $this->onDay($start, function () use ($company, $start, $due, $received): Membership {
            $membership = app(MembershipService::class)->create($company, $this->manager, ['starts_on' => $start->toDateString(), 'amount_due' => $due]);
            app(PaymentService::class)->record($membership, $this->manager, [
                'paid_on' => $start->toDateString(),
                'amount' => $received,
                'type' => PaymentType::Receipt,
                'method' => PaymentMethod::Transfer,
            ]);

            return app(MembershipActivationService::class)->activate($membership, $this->manager);
        });
    }

    private function submittedIngredient(
        Company $company,
        User $submitter,
        string $inci,
        string $supplier,
        string $name,
        string $reference,
        OrganicCertificationStatus $organic = OrganicCertificationStatus::Certified,
    ): LabIngredient {
        $path = 'documents/'.now()->format('Y/m').'/'.Str::uuid().'.pdf';
        Storage::disk('local')->put($path, $this->samplePdf);

        return app(LabIngredientCreationService::class)->createAndSubmit([
            'company_id' => $company->getKey(),
            'ingredient_ref_id' => IngredientRef::query()->where('normalized_inci', $inci)->valueOrFail('id'),
            'supplier_id' => Supplier::query()->where('legal_name', $supplier)->valueOrFail('id'),
            'commercial_name' => $name,
            'supplier_reference' => $reference,
            'grade' => $organic === OrganicCertificationStatus::Certified ? 'Biologique' : 'Cosmétique',
            'organic_certification_status' => $organic,
            'organic_content_percentage' => $organic === OrganicCertificationStatus::Certified ? 100 : 0,
        ], [[
            'type' => DocumentType::TechnicalSheet,
            'file_path' => $path,
            'original_name' => 'fiche-technique-'.Str::slug($name).'.pdf',
            'received_date' => ParisCalendar::today(),
            'issuer' => $supplier,
        ]], $submitter);
    }

    private function approvedIngredient(
        Company $company,
        User $submitter,
        CarbonImmutable $submittedOn,
        string $inci,
        string $supplier,
        string $name,
        string $reference,
        OrganicCertificationStatus $organic = OrganicCertificationStatus::Certified,
        ?CarbonImmutable $validUntil = null,
    ): LabIngredient {
        $ingredient = $this->onDay($submittedOn, fn (): LabIngredient => $this->submittedIngredient($company, $submitter, $inci, $supplier, $name, $reference, $organic));
        $this->onDay($submittedOn->addDays(5), fn () => app(IngredientReviewDecisionService::class)->approve($ingredient->latestReview()->firstOrFail(), $this->evaluator, $validUntil));

        return $ingredient;
    }

    /**
     * @param  list<array{LabIngredient, int}>  $lines
     */
    private function draft(Company $company, User $author, CarbonImmutable $day, string $code, string $description, array $lines): FormulaVersion
    {
        return $this->onDay($day, function () use ($company, $author, $code, $description, $lines): FormulaVersion {
            $formula = Formula::query()->create(['company_id' => $company->getKey(), 'internal_code' => $code, 'description' => $description, 'is_active' => true]);
            $version = app(FormulaVersionCreationService::class)->createDraft($formula, $author);

            foreach ($lines as $index => [$ingredient, $percentage]) {
                $version->lines()->create([
                    'ingredient_ref_id' => $ingredient->ingredient_ref_id,
                    'lab_ingredient_id' => $ingredient->getKey(),
                    'percentage' => $percentage,
                    'position' => $index + 1,
                ]);
            }

            return $version;
        });
    }

    private function acceptedFormula(FormulaVersion $version, User $submitter, CarbonImmutable $submittedOn): void
    {
        $this->onDay($submittedOn, fn () => app(FormulaVersionSubmissionService::class)->submit($version, $submitter));
        $evaluation = $version->evaluation()->firstOrFail();
        $this->onDay($submittedOn->addDay(), fn () => app(FormulaEvaluationService::class)->markComplete($evaluation, $this->evaluator));
        $this->onDay($submittedOn->addDays(10), function () use ($evaluation): void {
            app(FormulaEvaluationService::class)->answerChecks($evaluation, $this->evaluator, $evaluation->checks()->get()
                ->mapWithKeys(fn (EvaluationCheck $check): array => [$check->id => ['result' => EvaluationCheckResult::Compliant]])
                ->all());
            app(FormulaEvaluationDecisionService::class)->accept($evaluation, $this->evaluator, 'Formule conforme.');
        });
    }

    private function product(Company $company, string $category, string $name, string $brand, FormulaVersion $version, ?string $client = null): Product
    {
        return Product::query()->create([
            'company_id' => $company->getKey(),
            'product_category_id' => ProductCategory::query()->where('name', $category)->valueOrFail('id'),
            'name' => $name,
            'brand' => $brand,
            'white_label_client' => $client,
            'current_formula_version_id' => $version->getKey(),
            'commercial_status' => $version->isSubmitted() ? ProductCommercialStatus::Commercialise : ProductCommercialStatus::Brouillon,
        ]);
    }

    /**
     * @param  list<Product>  $products
     */
    private function attestation(Membership $membership, CarbonImmutable $day, array $products): void
    {
        $this->onDay($day, fn () => app(AttestationIssuanceService::class)->issue(
            $membership,
            $this->manager,
            array_map(fn (Product $product): int => $product->id, $products),
        ));
    }
}
