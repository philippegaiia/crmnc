<?php

use App\Enums\MembershipPaymentStatus;
use App\Enums\MembershipStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\MembershipActivationService;
use App\Services\MembershipPaymentStatusService;
use App\Services\MembershipService;
use App\Services\ParisCalendar;
use App\Services\PaymentService;
use App\Services\SettingsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2027-03-15 12:00:00');
    $this->manager = User::factory()->gestionnaire()->create();
    $this->company = Company::factory()->create();
    $this->memberships = app(MembershipService::class);
    $this->activation = app(MembershipActivationService::class);
    $this->payments = app(PaymentService::class);
    $this->paymentStatus = fn (Membership $membership): MembershipPaymentStatus => app(MembershipPaymentStatusService::class)->status($membership->refresh());

    $this->create = fn (string $startsOn = '2027-03-15', mixed $amountDue = '150.50'): Membership => $this->memberships
        ->create($this->company, $this->manager, ['starts_on' => $startsOn, 'amount_due' => $amountDue]);
    $this->pay = fn (Membership $membership, mixed $amount, PaymentType $type = PaymentType::Receipt): Payment => $this->payments
        ->record($membership, $this->manager, ['paid_on' => '2027-03-15', 'amount' => $amount, 'type' => $type, 'method' => PaymentMethod::Transfer]);
});

it('runs for twelve months from the start date', function (string $start, int $months, string $end) {
    app(SettingsService::class)->update([
        'sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => app(SettingsService::class)->criteria(), 'membership_months' => $months,
    ], User::factory()->admin()->create());

    $membership = ($this->create)($start);

    expect($membership->ends_on->toDateString())->toBe($end)
        ->and($membership->status)->toBe(MembershipStatus::Pending);
})->with([
    'ordinary' => ['2027-03-15', 12, '2028-03-14'],
    'first of January' => ['2027-01-01', 12, '2027-12-31'],
    '29 February' => ['2028-02-29', 12, '2029-02-28'],
    'short month' => ['2027-08-31', 6, '2028-02-29'],
]);

it('accepts a French amount and rejects invalid ones', function () {
    expect(($this->create)(amountDue: '1 150,50')->amount_due)->toBe('1150.50');

    foreach (['-1', 'abc', '10.123', null] as $invalid) {
        expect(fn () => ($this->create)('2029-01-01', $invalid))->toThrow(ValidationException::class);
    }
});

it('refuses overlapping memberships, including on the boundary days', function () {
    ($this->create)('2027-03-15');

    expect(fn () => ($this->create)('2028-03-14'))->toThrow(ValidationException::class, 'chevauche')
        ->and(fn () => ($this->create)('2026-03-16'))->toThrow(ValidationException::class, 'chevauche')
        ->and(($this->create)('2028-03-15')->exists)->toBeTrue()
        ->and(($this->create)('2026-03-15')->exists)->toBeTrue()
        ->and($this->memberships->create(Company::factory()->create(), $this->manager, ['starts_on' => '2027-03-15', 'amount_due' => 0])->exists)->toBeTrue();
});

it('proposes to renew the day after the current membership ends', function () {
    expect($this->memberships->proposedStart($this->company)->toDateString())->toBe('2027-03-15');

    ($this->create)('2027-02-01');
    expect($this->memberships->proposedStart($this->company)->toDateString())->toBe('2028-02-01');

    $this->travelTo('2028-06-01 12:00:00');
    expect($this->memberships->proposedStart($this->company)->toDateString())->toBe('2028-06-01');
});

it('activates only by hand, recording who and when', function () {
    $membership = ($this->create)();
    ($this->pay)($membership, '150.50');

    expect($membership->refresh()->status)->toBe(MembershipStatus::Pending)
        ->and(($this->paymentStatus)($membership))->toBe(MembershipPaymentStatus::Paid)
        ->and($this->company->isActiveMember())->toBeFalse();

    $active = $this->activation->activate($membership, $this->manager);

    expect($active->status)->toBe(MembershipStatus::Active)
        ->and($active->activated_by)->toBe($this->manager->getKey())
        ->and($active->activated_at->toDateTimeString())->toBe('2027-03-15 12:00:00')
        ->and($this->company->isActiveMember())->toBeTrue()
        ->and(fn () => $this->activation->activate($active, $this->manager))->toThrow(ValidationException::class);
});

it('works out upcoming and expired memberships on the Paris day', function () {
    $membership = $this->activation->activate(($this->create)('2027-07-01'), $this->manager);
    expect($membership->currentStatus())->toBe(MembershipStatus::Upcoming);

    $this->travelTo('2027-06-30 22:30:00');
    expect($membership->currentStatus())->toBe(MembershipStatus::Active)->and($this->company->isActiveMember())->toBeTrue();

    $this->travelTo('2028-06-30 21:59:00');
    expect($membership->currentStatus())->toBe(MembershipStatus::Active);

    $this->travelTo('2028-06-30 22:01:00');
    expect($membership->currentStatus())->toBe(MembershipStatus::Expired)->and($this->company->isActiveMember())->toBeFalse();
});

it('terminates with a date and a reason, then frees the following days', function () {
    $membership = $this->activation->activate(($this->create)('2027-01-10'), $this->manager);

    foreach ([['2027-03-16', 'Départ'], ['2027-01-09', 'Départ'], ['2027-03-01', '  ']] as [$date, $reason]) {
        expect(fn () => $this->activation->terminate($membership, $this->manager, $date, $reason))->toThrow(ValidationException::class);
    }

    $terminated = $this->activation->terminate($membership, $this->manager, '2027-03-01', 'Cessation d’activité');

    expect($terminated->currentStatus())->toBe(MembershipStatus::Terminated)
        ->and($terminated->terminated_by)->toBe($this->manager->getKey())
        ->and($this->company->isActiveMember())->toBeFalse()
        ->and(fn () => ($this->create)('2027-03-01'))->toThrow(ValidationException::class)
        ->and(($this->create)('2027-03-02')->exists)->toBeTrue();
});

it('can terminate a renewal that has not started yet', function () {
    $renewal = $this->activation->activate(($this->create)('2027-07-01'), $this->manager);
    $this->activation->terminate($renewal, $this->manager, '2027-03-15', 'Ne renouvelle pas');

    expect($renewal->refresh()->currentStatus())->toBe(MembershipStatus::Terminated)
        ->and(($this->create)('2027-07-01')->exists)->toBeTrue();
});

it('fixes the dates at activation but lets the amount be corrected until termination', function () {
    $membership = ($this->create)();
    $this->memberships->update($membership, $this->manager, ['starts_on' => '2027-04-01', 'amount_due' => 100]);
    expect($membership->refresh()->ends_on->toDateString())->toBe('2028-03-31');

    $this->activation->activate($membership, $this->manager);
    $this->memberships->update($membership->refresh(), $this->manager, ['amount_due' => 120]);
    expect($membership->refresh()->amount_due)->toBe('120.00')
        ->and(fn () => $this->memberships->update($membership, $this->manager, ['starts_on' => '2027-05-01', 'amount_due' => 120]))->toThrow(ValidationException::class)
        ->and(fn () => $membership->refresh()->update(['ends_on' => '2030-01-01']))->toThrow(ValidationException::class)
        ->and(fn () => $membership->refresh()->update(['status' => MembershipStatus::Pending]))->toThrow(ValidationException::class);

    $this->activation->terminate($membership->refresh(), $this->manager, '2027-03-15', 'Fin');
    expect(fn () => $this->memberships->update($membership->refresh(), $this->manager, ['amount_due' => 1]))->toThrow(ValidationException::class);
});

it('deletes only a pending membership without payments', function () {
    $pending = ($this->create)();
    $paid = ($this->create)('2029-01-01');
    ($this->pay)($paid, 10);

    $this->memberships->delete($pending, $this->manager);

    expect(Membership::query()->whereKey($pending->getKey())->exists())->toBeFalse()
        ->and(fn () => $paid->delete())->toThrow(ValidationException::class)
        ->and(fn () => $this->activation->activate($paid->refresh(), $this->manager)->delete())->toThrow(ValidationException::class);
});

it('works out the payment status', function (mixed $due, array $movements, MembershipPaymentStatus $expected) {
    $membership = ($this->create)(amountDue: $due);

    foreach ($movements as [$amount, $type]) {
        ($this->pay)($membership, $amount, $type);
    }

    expect(($this->paymentStatus)($membership))->toBe($expected);
})->with([
    'nothing received' => ['100', [], MembershipPaymentStatus::Unpaid],
    'nothing due' => ['0', [], MembershipPaymentStatus::Paid],
    'part received' => ['100', [['99.99', PaymentType::Receipt]], MembershipPaymentStatus::Partial],
    'cents add up exactly' => ['0.30', [['0.10', PaymentType::Receipt], ['0.20', PaymentType::Receipt]], MembershipPaymentStatus::Paid],
    'part refunded' => ['100', [['100', PaymentType::Receipt], ['40', PaymentType::Refund]], MembershipPaymentStatus::Partial],
    'all refunded' => ['100', [['100', PaymentType::Receipt], ['100', PaymentType::Refund]], MembershipPaymentStatus::Refunded],
]);

it('reports money received above the amount due', function () {
    $membership = ($this->create)(amountDue: 100);
    ($this->pay)($membership, 120);

    expect(app(MembershipPaymentStatusService::class)->overpaidCents($membership->refresh()))->toBe(2000);
});

it('rejects impossible payments', function (array $changes) {
    $membership = ($this->create)();

    expect(fn () => $this->payments->record($membership, $this->manager, [
        'paid_on' => '2027-03-15', 'amount' => 10, 'type' => PaymentType::Receipt, 'method' => PaymentMethod::Transfer, ...$changes,
    ]))->toThrow(ValidationException::class);
})->with([
    'zero' => [['amount' => 0]],
    'negative' => [['amount' => -5]],
    'future' => [['paid_on' => '2027-03-16']],
    'refund above receipts' => [['type' => PaymentType::Refund]],
    'unknown method' => [['method' => 'troc']],
]);

it('cancels a payment with a reason instead of changing it', function () {
    $membership = ($this->create)(amountDue: 100);
    $receipt = ($this->pay)($membership, 100);
    $refund = ($this->pay)($membership, 30, PaymentType::Refund);

    expect(fn () => $receipt->update(['amount' => 1]))->toThrow(ValidationException::class)
        ->and(fn () => $receipt->refresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => $this->payments->cancel($receipt, $this->manager, 'Erreur'))->toThrow(ValidationException::class, 'remboursements')
        ->and(fn () => $this->payments->cancel($refund, $this->manager, ' '))->toThrow(ValidationException::class);

    $this->payments->cancel($refund, $this->manager, 'Saisi deux fois');
    expect(($this->paymentStatus)($membership))->toBe(MembershipPaymentStatus::Paid)
        ->and($refund->refresh()->cancel_reason)->toBe('Saisi deux fois')
        ->and(fn () => $this->payments->cancel($refund, $this->manager, 'Encore'))->toThrow(ValidationException::class);

    $this->payments->cancel($receipt->refresh(), $this->manager, 'Erreur');
    expect(($this->paymentStatus)($membership))->toBe(MembershipPaymentStatus::Unpaid);
});

it('reserves every change for administrators and managers', function (string $role) {
    $membership = ($this->create)();
    $payment = ($this->pay)($membership, 10);
    $user = $role === 'adherent' ? User::factory()->adherent($this->company)->create() : User::factory()->{$role}()->create();

    expect(fn () => $this->memberships->create($this->company, $user, ['starts_on' => '2029-01-01', 'amount_due' => 1]))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->memberships->update($membership, $user, ['amount_due' => 1]))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->memberships->delete($membership, $user))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->activation->activate($membership, $user))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->activation->terminate($membership, $user, '2027-03-15', 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->payments->record($membership, $user, []))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->payments->cancel($payment, $user, 'x'))->toThrow(AuthorizationException::class)
        ->and($user->can('view', $membership))->toBeTrue();
})->with(['evaluateur', 'adherent']);

it('keeps memberships and payments inside the company', function () {
    $membership = ($this->create)();
    $payment = ($this->pay)($membership, 10);
    $stranger = User::factory()->adherent()->create();
    $inactive = User::factory()->gestionnaire()->create(['is_active' => false]);

    expect($stranger->can('view', $membership))->toBeFalse()
        ->and($stranger->can('view', $payment))->toBeFalse()
        ->and($inactive->can('view', $membership))->toBeFalse()
        ->and($inactive->can('create', Membership::class))->toBeFalse();
});

it('proposes the default fee from the settings', function () {
    expect($this->memberships->defaultFee())->toBeNull();

    $settings = app(SettingsService::class);
    $settings->update(['sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => $settings->criteria(), 'membership_fee' => '180,00'], User::factory()->admin()->create());

    expect($this->memberships->defaultFee())->toBe('180.00')
        ->and(ParisCalendar::today()->toDateString())->toBe('2027-03-15');
});

it('keeps the agreed duration of an existing membership when the setting changes', function () {
    $membership = ($this->create)('2027-03-15');
    app(SettingsService::class)->update([
        'sla_days' => 15, 'total_tolerance' => 0.01, 'criteria' => app(SettingsService::class)->criteria(), 'membership_months' => 6,
    ], User::factory()->admin()->create());

    $this->memberships->update($membership, $this->manager, ['starts_on' => '2027-03-15', 'amount_due' => '99']);
    expect($membership->refresh()->ends_on->toDateString())->toBe('2028-03-14');

    $this->memberships->update($membership, $this->manager, ['starts_on' => '2027-04-01', 'amount_due' => '99']);
    expect($membership->refresh()->ends_on->toDateString())->toBe('2028-03-31');
});

it('ignores a renewal terminated before it began when proposing the next start', function () {
    $renewal = $this->activation->activate(($this->create)('2027-07-01'), $this->manager);
    $this->activation->terminate($renewal, $this->manager, '2027-03-15', 'Annulée');

    expect($this->memberships->proposedStart($this->company)->toDateString())->toBe('2027-03-15');
});

it('never lets a user who handled a membership or payment be deleted', function (string $action) {
    $admin = User::factory()->admin()->create();
    expect($admin->can('delete', $this->manager))->toBeTrue();
    $membership = Membership::factory()->for($this->company)->create();
    $other = User::factory()->gestionnaire()->create();

    match ($action) {
        'activated' => $this->activation->activate($membership, $this->manager),
        'terminated' => $this->activation->terminate($this->activation->activate($membership, $other), $this->manager, '2027-03-15', 'Départ'),
        'recorded' => ($this->pay)($membership, 10),
        'cancelled' => $this->payments->cancel(Payment::factory()->for($membership)->create(['recorded_by' => $other->getKey()]), $this->manager, 'Erreur'),
    };

    expect($admin->can('delete', $this->manager))->toBeFalse();
})->with(['activated', 'terminated', 'recorded', 'cancelled']);
