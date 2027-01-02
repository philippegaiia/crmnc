<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PaymentType: string implements HasColor, HasLabel
{
    case Receipt = 'encaissement';
    case Refund = 'remboursement';

    public function getLabel(): string
    {
        return match ($this) {
            self::Receipt => 'Encaissement',
            self::Refund => 'Remboursement',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Receipt => 'success',
            self::Refund => 'warning',
        };
    }
}
