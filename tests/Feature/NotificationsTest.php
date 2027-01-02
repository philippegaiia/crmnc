<?php

use App\Enums\ActivityType;
use App\Enums\DerogationScope;
use App\Enums\EvaluationStatus;
use App\Enums\FormulaVersionStatus;
use App\Models\Attestation;
use App\Models\Company;
use App\Models\Derogation;
use App\Models\Formula;
use App\Models\FormulaEvaluation;
use App\Models\FormulaVersion;
use App\Models\IngredientReview;
use App\Models\LabIngredient;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\FollowUpNotification;
use App\Services\ActivityService;
use App\Services\AttestationIssuanceService;
use App\Services\DerogationService;
use App\Services\FormulaEvaluationDecisionService;
use App\Services\FormulaEvaluationService;
use App\Services\FormulaEvaluationSlaService;
use App\Services\FormulaVersionSubmissionService;
use App\Services\IngredientReviewDecisionService;
use App\Services\IngredientReviewSubmissionService;
use App\Services\MembershipActivationService;
use App\Services\ParisCalendar;
use App\Services\SettingsService;
use Database\Seeders\DemoSeeder;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    config([
        'membership.association_address' => '1 rue de la Paix, Paris',
        'membership.signatory_name' => 'Signataire',
        'membership.signatory_role' => 'Présidence',
    ]);
    $this->seed(DemoSeeder::class);
    DB::table('notifications')->delete();

    $account = fn (string $email): User => User::query()->where('email', $email)->sole();
    $this->admin = $account('admin@crmnc.test');
    $this->ines = $account('ines@crmnc.test');
    $this->evaluator = $account('comite@crmnc.test');
    $this->hugo = $account('cremes@crmnc.test');
    $this->marion = $account('adherent@crmnc.test');
    $this->ingredient = fn (string $name): LabIngredient => LabIngredient::query()->where('commercial_name', $name)->sole();
    $this->evaluation = fn (): FormulaEvaluation => Formula::query()->where('internal_code', 'CREME-MAINS')->sole()->versions()->sole()->evaluation;

    /** @var array<string, list<array{string, string}>> Messages received by each person: title and text. */
    $this->inbox = fn (): array => User::query()->whereHas('notifications')->get()
        ->mapWithKeys(fn (User $user): array => [$user->email => $user->notifications->map(fn ($message): array => [$message->data['title'], $message->data['body']])->all()])
        ->all();
    $this->link = fn (User $user): string => $user->notifications()->sole()->data['actions'][0]['url'];
});

it('tells the committee that an ingredient was submitted, or submitted again', function () {
    $aloe = ($this->ingredient)('Aloe vera 200:1');
    app(IngredientReviewSubmissionService::class)->submit($aloe, $this->hugo);

    expect(($this->inbox)())->toBe([$this->evaluator->email => [['Ingrédient soumis de nouveau', 'Aloe vera 200:1 (Laboratoire Crèmes du Vercors)']]])
        ->and(($this->link)($this->evaluator))->toContain('/admin/ingredient-reviews/'.$aloe->reviews()->max('id'));
});

it('tells administrators when no evaluator is active', function () {
    $this->evaluator->update(['is_active' => false]);
    app(IngredientReviewSubmissionService::class)->submit(($this->ingredient)('Aloe vera 200:1'), $this->hugo);

    expect(array_keys(($this->inbox)()))->toBe([$this->admin->email]);
});

it('tells the member what was decided about an ingredient, without the comment', function (string $action, array $message) {
    $inactive = User::factory()->adherent($this->hugo->company)->create(['is_active' => false]);
    $colleague = User::factory()->adherent($this->hugo->company)->create(['email' => 'collegue@crmnc.test']);
    $review = ($this->ingredient)('Extrait de mauve')->latestReview;
    $decisions = app(IngredientReviewDecisionService::class);

    match ($action) {
        'approve' => $decisions->approve($review, $this->evaluator, null, 'Remarque interne du comité'),
        'refuse' => $decisions->refuse($review, $this->evaluator, 'Remarque interne du comité'),
        'request' => $decisions->requestInformation($review, $this->evaluator, 'Remarque interne du comité'),
    };

    expect(($this->inbox)())->toEqualCanonicalizing([$this->hugo->email => [$message], $colleague->email => [$message]])
        ->and(DB::table('notifications')->where('data', 'like', '%Remarque interne%')->exists())->toBeFalse()
        ->and($inactive->notifications()->exists())->toBeFalse()
        ->and(($this->link)($this->hugo))->toContain('/portal/lab-ingredients/'.$review->lab_ingredient_id);
})->with([
    ['approve', ['Ingrédient approuvé', 'Extrait de mauve']],
    ['refuse', ['Ingrédient refusé', 'Extrait de mauve']],
    ['request', ['Informations demandées', 'Extrait de mauve']],
]);

it('says nothing when a review only begins', function () {
    app(IngredientReviewDecisionService::class)->startReview(($this->ingredient)('Extrait de mauve')->latestReview, $this->evaluator);

    expect(($this->inbox)())->toBe([]);
});

it('tells the committee that a formula was submitted', function () {
    $version = Formula::query()->where('internal_code', 'CREME-VISAGE')->sole()->versions()->sole();
    $version->lines()->whereIn('lab_ingredient_id', [($this->ingredient)('Aloe vera 200:1')->id, ($this->ingredient)('Extrait de mauve')->id])->delete();
    $version->lines()->where('position', 1)->sole()->update(['percentage' => 77]);
    app(FormulaVersionSubmissionService::class)->submit($version, $this->hugo);

    expect(($this->inbox)())->toBe([$this->evaluator->email => [['Nouvelle formule à contrôler', 'CREME-VISAGE, version 1 (Laboratoire Crèmes du Vercors)']]])
        ->and(($this->link)($this->evaluator))->toContain('/admin/formula-evaluations/'.$version->evaluation()->value('id'));
});

it('tells the member how the formula is going', function (string $action, string $title) {
    $evaluation = ($this->evaluation)();

    if ($action === 'incomplete') {
        FormulaEvaluation::query()->whereKey($evaluation)->update(['workflow_status' => EvaluationStatus::ToCheck]);
        FormulaVersion::query()->whereKey($evaluation->formula_version_id)->update(['workflow_status' => FormulaVersionStatus::Soumis]);
    }

    if ($action === 'accept') {
        $evaluation->checks()->update(['result' => 'conforme']);
    }

    match ($action) {
        'incomplete' => app(FormulaEvaluationService::class)->markIncomplete($evaluation, $this->evaluator, 'Remarque interne'),
        'pause' => app(FormulaEvaluationSlaService::class)->pause($evaluation, $this->evaluator, 'Remarque interne'),
        'accept' => app(FormulaEvaluationDecisionService::class)->accept($evaluation, $this->evaluator, 'Remarque interne'),
        'refuse' => app(FormulaEvaluationDecisionService::class)->refuse($evaluation, $this->evaluator, 'Remarque interne'),
    };

    expect(($this->inbox)())->toBe([$this->hugo->email => [[$title, 'CREME-MAINS, version 1']]])
        ->and(($this->link)($this->hugo))->toContain('/portal/formula-versions/'.$evaluation->formula_version_id);
})->with([
    ['incomplete', 'Dossier incomplet'],
    ['pause', 'Informations demandées'],
    ['accept', 'Formule acceptée'],
    ['refuse', 'Formule refusée'],
]);

it('tells the member about derogations and links to the ingredient', function () {
    $ingredient = ($this->ingredient)('Extrait de mauve');
    $derogation = app(DerogationService::class)->grant($ingredient, $this->evaluator, [
        'scope' => DerogationScope::AllUses,
        'reason' => 'Motif interne',
        'effective_from' => ParisCalendar::today()->toDateString(),
        'expires_at' => ParisCalendar::today()->addMonth()->toDateString(),
    ]);
    expect(($this->inbox)())->toBe([$this->hugo->email => [['Dérogation accordée', 'Extrait de mauve']]])
        ->and(($this->link)($this->hugo))->toContain('/portal/lab-ingredients/'.$ingredient->id);

    DB::table('notifications')->delete();
    app(DerogationService::class)->lift($derogation, $this->evaluator, 'Motif interne');
    expect(($this->inbox)())->toBe([$this->hugo->email => [['Dérogation levée', 'Extrait de mauve']]])
        ->and(Derogation::query()->whereKey($derogation)->whereNotNull('lifted_at')->exists())->toBeTrue();
});

it('tells the member that the membership is active', function () {
    $last = $this->hugo->company->memberships()->sole();
    $next = Membership::factory()->for($this->hugo->company)->create(['starts_on' => $last->ends_on->addDay(), 'ends_on' => $last->ends_on->addYear()]);
    app(MembershipActivationService::class)->activate($next, $this->ines);

    expect(($this->inbox)())->toBe([$this->hugo->email => [['Adhésion activée', 'Votre adhésion est valable '.$next->periodLabel().'.']]])
        ->and(($this->link)($this->hugo))->toContain('/portal/memberships/'.$next->id);
});

it('tells the member about each attestation', function () {
    $attestations = app(AttestationIssuanceService::class);
    $current = Attestation::query()->where('company_id', $this->marion->company_id)->latest('id')->firstOrFail();
    $products = $current->products()->pluck('product_id')->all();
    $received = function (): array {
        $inbox = ($this->inbox)();
        $link = ($this->link)($this->marion);
        DB::table('notifications')->delete();

        return [$inbox, $link];
    };

    $new = $attestations->replace($current, $this->ines, $products, 'Motif interne');
    [$inbox, $link] = $received();
    expect($inbox)->toBe([$this->marion->email => [['Attestation remplacée', "L'attestation {$new->number} remplace la {$current->number}."]]])
        ->and($link)->toContain('/portal/attestations/'.$new->id);

    $attestations->revoke($new, $this->ines, 'Motif interne');
    expect($received()[0])->toBe([$this->marion->email => [['Attestation révoquée', "L'attestation {$new->number} n'est plus valable."]]]);

    $issued = $attestations->issue($current->membership, $this->ines, $products);
    expect($received()[0])->toBe([$this->marion->email => [['Attestation disponible', "L'attestation {$issued->number} peut être téléchargée."]]]);
});

it('tells someone about a task given by someone else, once', function () {
    $activities = app(ActivityService::class);
    $company = Company::query()->where('legal_name', 'Atelier Sauge')->sole();
    $day = ParisCalendar::today()->addDays(3);
    $task = ['type' => ActivityType::Call, 'planned_on' => $day->toDateString()];
    $message = ['Nouvelle tâche', 'Appel, Atelier Sauge, pour le '.$day->format('d/m/Y')];

    $own = $activities->plan($company, $this->ines, [...$task, 'owner_id' => $this->ines->id]);
    expect(($this->inbox)())->toBe([]);

    $activities->update($own, $this->ines, [...$task, 'status' => 'a_faire', 'owner_id' => $this->admin->id, 'comment' => 'Note interne']);
    expect(($this->inbox)())->toBe([$this->admin->email => [$message]])
        ->and(($this->link)($this->admin))->toContain('/admin/companies/'.$company->id);

    $activities->update($own->refresh(), $this->ines, [...$task, 'status' => 'en_cours', 'owner_id' => $this->admin->id]);
    expect(($this->inbox)())->toBe([$this->admin->email => [$message]]);

    $activities->complete($own->refresh(), $this->admin, ['done_on' => ParisCalendar::today()->toDateString()], [...$task, 'owner_id' => $this->ines->id]);
    expect(($this->inbox)()[$this->ines->email])->toBe([$message]);
});

it('never notifies the person who acted', function () {
    $this->evaluator->update(['is_active' => false]);
    app(IngredientReviewSubmissionService::class)->submit(($this->ingredient)('Aloe vera 200:1'), $this->admin);

    expect(($this->inbox)())->toBe([]);
});

it('sends nothing when the change is undone', function () {
    try {
        DB::transaction(function (): void {
            app(IngredientReviewSubmissionService::class)->submit(($this->ingredient)('Aloe vera 200:1'), $this->hugo);
            throw new RuntimeException('Annulé');
        });
    } catch (RuntimeException) {
    }

    expect(($this->inbox)())->toBe([])
        ->and(($this->ingredient)('Aloe vera 200:1')->reviews()->count())->toBe(1);
});

it('keeps the decision when a message cannot be sent', function () {
    Exceptions::fake();
    Notification::swap(new class implements Dispatcher
    {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('Panne');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null): void
        {
            throw new RuntimeException('Panne');
        }
    });

    $review = app(IngredientReviewDecisionService::class)->approve(($this->ingredient)('Extrait de mauve')->latestReview, $this->evaluator, null);

    expect(IngredientReview::query()->findOrFail($review->id)->decision?->value)->toBe('approuve');
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Panne');
});

it('sends emails only when they are switched on', function () {
    Mail::fake();
    $message = new FollowUpNotification('Titre', 'Texte', 'https://crmnc.test/portal');
    expect($message->via())->toBe(['database']);

    Config::set('features.emails', true);
    expect($message->via())->toBe(['database', 'mail'])
        ->and($message->viaConnections())->toBe(['database' => 'sync']);

    $mail = $message->toMail($this->hugo);
    $html = (string) $mail->render();
    expect($mail->subject)->toBe('Titre')
        ->and($html)->toContain('Bonjour Hugo Ferrand,', 'Texte', 'https://crmnc.test/portal', app(SettingsService::class)->association()['name'])
        ->not->toContain('Regards')->not->toContain('having trouble')->not->toContain('All rights reserved');
});

it('shows the bell with the messages of the person signed in', function (string $email, string $panel, string $seen, string $hidden) {
    app(IngredientReviewSubmissionService::class)->submit(($this->ingredient)('Aloe vera 200:1'), $this->hugo);
    app(IngredientReviewDecisionService::class)->approve(($this->ingredient)('Extrait de mauve')->latestReview, $this->evaluator, null);

    $this->actingAs(User::query()->where('email', $email)->sole());
    Filament::setCurrentPanel($panel);
    get("/{$panel}")->assertOk()->assertSeeLivewire(DatabaseNotifications::class);
    $titles = collect(livewire(DatabaseNotifications::class)->instance()->getNotifications()->items())->map(fn ($message): string => $message->data['title']);
    expect($titles)->toContain($seen)->not->toContain($hidden);
})->with([
    ['comite@crmnc.test', 'admin', 'Ingrédient soumis de nouveau', 'Ingrédient approuvé'],
    ['cremes@crmnc.test', 'portal', 'Ingrédient approuvé', 'Ingrédient soumis de nouveau'],
]);

it('removes the messages of a deleted user', function () {
    $user = User::factory()->adherent($this->hugo->company)->create();
    $user->notify(new FollowUpNotification('Titre', 'Texte', 'https://crmnc.test/portal'));
    $user->delete();

    expect(DB::table('notifications')->count())->toBe(0);
});

it('never turns a name typed by a member into a link in an email', function () {
    $mail = new FollowUpNotification('Nouvel ingrédient à revoir', 'Huile [cliquez](https://evil.test) <a href="https://evil.test">ici</a>', 'https://crmnc.test/admin')->toMail($this->evaluator);

    expect((string) $mail->render())->not->toMatch('/<a[^>]*evil/')->toContain('[cliquez](https://evil.test)');
});
