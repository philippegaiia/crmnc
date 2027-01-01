<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Upcoming and Expired are worked out from the dates and never stored (see Membership::currentStatus()).
 */
enum MembershipStatus: string implements HasColor, HasLabel
{
    case Pending = 'en_attente';
    case Active = 'active';
    case Terminated = 'resiliee';
    case Upcoming = 'a_venir';
    case Expired = 'expiree';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Active => 'Active',
            self::Terminated => 'Résiliée',
            self::Upcoming => 'À venir',
            self::Expired => 'Expirée',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Active => 'success',
            self::Terminated => 'danger',
            self::Upcoming => 'info',
            self::Expired => 'gray',
        };
    }
}
