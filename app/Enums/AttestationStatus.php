<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AttestationStatus: string implements HasColor, HasLabel
{
    case Issued = 'emise';
    case Replaced = 'remplacee';
    case Revoked = 'revoquee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Issued => 'Émise',
            self::Replaced => 'Remplacée',
            self::Revoked => 'Révoquée',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Issued => 'success',
            self::Replaced => 'gray',
            self::Revoked => 'danger',
        };
    }
}
