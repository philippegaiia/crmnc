<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvaluationDecision: string implements HasColor, HasLabel
{
    case Accepted = 'acceptee';
    case Refused = 'refusee';

    public function getLabel(): string
    {
        return match ($this) {
            self::Accepted => 'Acceptée',
            self::Refused => 'Refusée',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Accepted => 'success',
            self::Refused => 'danger',
        };
    }
}
