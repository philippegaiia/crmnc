<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DerogationStatus: string implements HasColor, HasLabel
{
    case Upcoming = 'a_venir';
    case Active = 'active';
    case Expired = 'expiree';
    case Lifted = 'levee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Upcoming => 'À venir',
            self::Active => 'Active',
            self::Expired => 'Expirée',
            self::Lifted => 'Levée',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Upcoming => 'info',
            self::Active => 'success',
            self::Expired => 'danger',
            self::Lifted => 'gray',
        };
    }
}
