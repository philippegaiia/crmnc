<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvaluationStatus: string implements HasColor, HasLabel
{
    case ToCheck = 'a_controler';
    case Incomplete = 'incomplet';
    case UnderStudy = 'en_etude';
    case Waiting = 'en_attente';
    case Decided = 'decide';

    public function getLabel(): string
    {
        return match ($this) {
            self::ToCheck => 'À contrôler',
            self::Incomplete => 'Incomplet',
            self::UnderStudy => 'En étude',
            self::Waiting => 'En attente',
            self::Decided => 'Décidé',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ToCheck => 'info',
            self::Incomplete => 'warning',
            self::UnderStudy => 'primary',
            self::Waiting => 'warning',
            self::Decided => 'gray',
        };
    }
}
