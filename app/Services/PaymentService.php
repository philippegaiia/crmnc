<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\Concerns\NormalizesAmounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Records money received or refunded. Mistakes are cancelled, never edited, and the net amount never goes below zero.
 */
class PaymentService
{
    use NormalizesAmounts;

    public function __construct(private readonly MembershipPaymentStatusService $paymentStatus) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function record(Membership $membership, User $actor, array $data): Payment
    {
        Gate::forUser($actor)->authorize('create', Payment::class);

        $data['amount'] = self::normalizeAmount($data['amount'] ?? null);
        $validated = Validator::make($data, [
            'paid_on' => ['required', 'date', 'after:2000-01-01', 'before_or_equal:'.ParisCalendar::today()->toDateString()],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999'],
            'type' => ['required', Rule::enum(PaymentType::class)],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:255'],
        ], [
            'paid_on.before_or_equal' => 'La date du paiement ne peut pas être dans le futur.',
        ])->validate();

        return DB::transaction(function () use ($membership, $actor, $validated): Payment {
            $fresh = $this->lock($membership->getKey());
            $payment = new Payment([...$validated, 'membership_id' => $fresh->getKey(), 'recorded_by' => $actor->getKey()]);

            if ($this->paymentStatus->netCents($fresh) + $payment->signedCents() < 0) {
                throw ValidationException::withMessages(['amount' => 'Un remboursement ne peut pas dépasser le montant encaissé.']);
            }

            $payment->save();

            return $payment;
        });
    }

    public function cancel(Payment $payment, User $actor, string $reason): Payment
    {
        Gate::forUser($actor)->authorize('cancel', $payment);

        $validated = Validator::make(['cancel_reason' => trim($reason)], [
            'cancel_reason' => ['required', 'string', 'max:5000'],
        ])->validate();

        return DB::transaction(function () use ($payment, $actor, $validated): Payment {
            $membership = $this->lock($payment->membership_id);
            $fresh = Payment::query()->whereKey($payment->getKey())->firstOrFail();

            if ($fresh->cancelled_at !== null) {
                throw ValidationException::withMessages(['payment' => 'Ce paiement a déjà été annulé.']);
            }

            if ($this->paymentStatus->netCents($membership) - $fresh->signedCents() < 0) {
                throw ValidationException::withMessages(['payment' => "Annulez d'abord les remboursements qui dépendent de cet encaissement."]);
            }

            Payment::query()->whereKey($fresh->getKey())->update([
                ...$validated,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);

            return $payment->refresh();
        });
    }

    private function lock(int $membershipId): Membership
    {
        return Membership::query()->whereKey($membershipId)->lockForUpdate()->firstOrFail();
    }
}
