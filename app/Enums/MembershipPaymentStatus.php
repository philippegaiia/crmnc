<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Worked out from the payments and never stored (see MembershipPaymentStatusService).
 */
enum MembershipPaymentStatus: string implements HasColor, HasLabel
{
    case Unpaid = 'non_paye';
    case Partial = 'partiel';
    case Paid = 'paye';
    case Refunded = 'rembourse';

    public function getLabel(): string
    {
        return match ($this) {
            self::Unpaid => 'Non payé',
            self::Partial => 'Partiel',
            self::Paid => 'Payé',
            self::Refunded => 'Remboursé',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Unpaid => 'danger',
            self::Partial => 'warning',
            self::Paid => 'success',
            self::Refunded => 'gray',
        };
    }
}
