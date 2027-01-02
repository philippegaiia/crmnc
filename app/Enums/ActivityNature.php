<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ActivityNature: string implements HasColor, HasLabel
{
    case Event = 'evenement';
    case Task = 'tache';

    public function getLabel(): string
    {
        return match ($this) {
            self::Event => 'Activité',
            self::Task => 'Tâche',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Event => 'gray',
            self::Task => 'info',
        };
    }
}
