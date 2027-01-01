<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    case Transfer = 'virement';
    case Cheque = 'cheque';
    case Card = 'carte';
    case Other = 'autre';

    public function getLabel(): string
    {
        return match ($this) {
            self::Transfer => 'Virement',
            self::Cheque => 'Chèque',
            self::Card => 'Carte',
            self::Other => 'Autre',
        };
    }
}
