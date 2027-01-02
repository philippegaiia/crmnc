<?php

namespace App\Services;

use App\Enums\MembershipPaymentStatus;
use App\Enums\PaymentType;
use App\Models\Membership;
use App\Models\Payment;

/**
 * Compares the amount due with receipts minus refunds, in whole cents. Informative only.
 */
class MembershipPaymentStatusService
{
    public function status(Membership $membership): MembershipPaymentStatus
    {
        $net = $this->netCents($membership);

        return match (true) {
            $net >= $this->dueCents($membership) => MembershipPaymentStatus::Paid,
            $net > 0 => MembershipPaymentStatus::Partial,
            $this->hasRefund($membership) => MembershipPaymentStatus::Refunded,
            default => MembershipPaymentStatus::Unpaid,
        };
    }

    public function netCents(Membership $membership): int
    {
        return (int) $membership->loadMissing('payments')->payments->sum(fn (Payment $payment): int => $payment->signedCents());
    }

    public function overpaidCents(Membership $membership): int
    {
        return max(0, $this->netCents($membership) - $this->dueCents($membership));
    }

    public function remainingCents(Membership $membership): int
    {
        return max(0, $this->dueCents($membership) - $this->netCents($membership));
    }

    private function dueCents(Membership $membership): int
    {
        return (int) round((float) $membership->amount_due * 100);
    }

    private function hasRefund(Membership $membership): bool
    {
        return $membership->payments->contains(fn (Payment $payment): bool => $payment->cancelled_at === null && $payment->type === PaymentType::Refund);
    }
}
